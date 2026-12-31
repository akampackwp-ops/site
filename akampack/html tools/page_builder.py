"""Compile a reviewed structured page specification into semantic, escaped HTML and isolated CSS."""
from __future__ import annotations
import html
import json
import re
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urlparse

SAFE_TAGS = {"hero", "prose", "feature-grid", "cards", "stats", "logo-cloud", "testimonials", "product-showcase", "media-showcase", "technical-showcase", "factory-story", "editorial-showcase", "image", "cta", "split", "steps", "accordion", "gallery", "comparison", "tabs", "group"}
def esc(value):
    return html.escape(str(value), quote=True)
def safe_url(value, image=False):
    if not isinstance(value,str) or not value.strip() or any(ord(c)<32 for c in value):
        raise ValueError("URL must be a non-empty safe string.")
    parsed=urlparse(value.strip())
    if parsed.scheme and parsed.scheme.lower() not in ({"http","https"} if image else {"http","https","mailto","tel"}):
        raise ValueError("Unsafe URL scheme.")
    if value.strip().startswith("//"):
        raise ValueError("Protocol-relative URLs are not allowed.")
    return value.strip()
def slug_for(name):
    stem=Path(name).stem.lower()
    slug=re.sub(r"[^a-z0-9_-]+","-",stem).strip("-")
    return slug or "page"
def validate_brand_source(source, site_root):
    normalized=source.replace("\\","/") if isinstance(source,str) else ""
    if (not normalized or normalized.startswith("/") or re.match(r"^[A-Za-z]:",normalized) or
        ".." in Path(normalized).parts):
        raise ValueError("Brand source must be a relative docs-brand path.")
    if not site_root:
        raise ValueError("A configured site root is required to verify docs-brand sources.")
    docs_root=(Path(site_root).resolve()/"docs-brand").resolve()
    candidate=(docs_root/normalized).resolve()
    try: candidate.relative_to(docs_root)
    except ValueError: raise ValueError("Brand source resolves outside docs-brand.")
    if not candidate.is_file():
        raise ValueError(f"Brand source not found in docs-brand: {source}")
    return normalized
def validate_spec(spec, page_name, site_root):
    if not isinstance(spec,dict): raise ValueError("Specification root must be an object.")
    title=spec.get("title")
    if not isinstance(title,str) or not title.strip(): raise ValueError("A non-empty page title is required.")
    lang=spec.get("lang","fa")
    if not isinstance(lang,str): raise ValueError("lang must be a language-tag string.")
    direction=spec.get("dir","rtl" if lang in {"fa","ar","he","ur"} else "ltr")
    if not re.fullmatch(r"[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*",lang): raise ValueError("Invalid language tag.")
    if direction not in {"ltr","rtl"}: raise ValueError("dir must be ltr or rtl.")
    sections=spec.get("sections")
    if not isinstance(sections,list) or not sections: raise ValueError("At least one section is required.")
    if not isinstance(sections[0],dict): raise ValueError("The first section must be an object.")
    if sections[0].get("type")!="hero" or sum(1 for x in sections if isinstance(x,dict) and x.get("type")=="hero")!=1:
        raise ValueError("Exactly one hero section is required and it must be first (the page H1).")
    for index,section in enumerate(sections,1):
        if not isinstance(section,dict): raise ValueError(f"Section {index} must be an object.")
        kind=section.get("type")
        if kind not in SAFE_TAGS: raise ValueError(f"Section {index}: unsupported type {kind!r}.")
        if not isinstance(section.get("heading"),str) or not section["heading"].strip(): raise ValueError(f"Section {index}: heading is required.")
        if kind in {"hero","prose","cta"} and not isinstance(section.get("body",""),str): raise ValueError(f"Section {index}: body must be text.")
        if kind=="prose":
            paragraphs=section.get("paragraphs",[])
            if not isinstance(paragraphs,list) or any(not isinstance(p,str) for p in paragraphs):
                raise ValueError("prose paragraphs must be a list of strings.")
        variants={
            "hero":{"centered","split","minimal"},
            "split":{"balanced","image-dominant","copy-dominant"},
            "cards":{"standard","editorial","compact"},
            "stats":{"boxed","inline","featured"},
            "testimonials":{"cards","featured","minimal"},
            "product-showcase":{"grid","horizontal"},
            "media-showcase":{"balanced","image-dominant","overlap","stacked"},
            "technical-showcase":{"grid","table","split"},
            "factory-story":{"timeline","editorial","process"},
            "editorial-showcase":{"asymmetric","diptych","essay"}
        }
        if "variant" in section:
            allowed=variants.get(kind)
            if allowed is None or section["variant"] not in allowed:
                raise ValueError(f"Unsupported {kind} variant: {section['variant']!r}.")
        appearance=section.get("appearance")
        if appearance is not None:
            if not isinstance(appearance,dict):
                raise ValueError("section appearance must be an object.")
            allowed_appearance={"background","color","border_color","padding_block_px","padding_inline_px","content_width_px","text_align","radius_px","border_width_px"}
            unknown=set(appearance)-allowed_appearance
            if unknown:
                raise ValueError("Unsupported section appearance properties: "+", ".join(sorted(unknown)))
            for key in ("background","color","border_color"):
                if key in appearance and (not isinstance(appearance[key],str) or not re.fullmatch(r"#[0-9a-fA-F]{6}",appearance[key])):
                    raise ValueError(f"appearance.{key} must be a six-digit hexadecimal color.")
            for key,minimum,maximum in (("padding_block_px",0,160),("padding_inline_px",0,120),
                                        ("content_width_px",320,1600),("radius_px",0,40),("border_width_px",0,8)):
                if key in appearance and (not isinstance(appearance[key],int) or isinstance(appearance[key],bool) or not minimum<=appearance[key]<=maximum):
                    raise ValueError(f"appearance.{key} must be an integer from {minimum} to {maximum}.")
            if "text_align" in appearance and appearance["text_align"] not in {"start","center","end","justify"}:
                raise ValueError("appearance.text_align must be start, center, end, or justify.")
        if kind=="hero" and section.get("image") is not None:
            image=section["image"]
            if not isinstance(image,dict): raise ValueError("Hero image must be an object.")
            safe_url(image.get("src"),image=True)
            if not isinstance(image.get("alt"),str) or not image["alt"].strip():
                raise ValueError("Hero image requires meaningful non-empty alt text.")
        if kind=="factory-story":
            source=section.get("source")
            validate_brand_source(source,site_root)
            image=section.get("image")
            if not isinstance(image,dict):
                raise ValueError("factory-story requires a primary image object.")
            safe_url(image.get("src"),image=True)
            if not isinstance(image.get("alt"),str) or not image["alt"].strip():
                raise ValueError("factory-story primary image requires meaningful alt text.")
            if section.get("image_fit","cover") not in {"cover","contain"}:
                raise ValueError("factory-story image_fit must be cover or contain.")
            if section.get("variant","timeline") not in {"timeline","editorial","process"}:
                raise ValueError("factory-story variant must be timeline, editorial, or process.")
            chapters=section.get("chapters")
            if not isinstance(chapters,list) or not 2<=len(chapters)<=8:
                raise ValueError("factory-story requires between two and eight chapters.")
            for chapter in chapters:
                if not isinstance(chapter,dict) or not all(isinstance(chapter.get(key),str) and chapter[key].strip() for key in ("title","body","source")):
                    raise ValueError("Each factory-story chapter requires title, body, and source.")
                validate_brand_source(chapter["source"],site_root)
                chapter_image=chapter.get("image")
                if chapter_image is not None:
                    if not isinstance(chapter_image,dict): raise ValueError("Factory story chapter image must be an object.")
                    safe_url(chapter_image.get("src"),image=True)
                    if not isinstance(chapter_image.get("alt"),str) or not chapter_image["alt"].strip():
                        raise ValueError("Factory story chapter images require meaningful alt text.")
                if "date_label" in chapter and (not isinstance(chapter["date_label"],str) or not chapter["date_label"].strip()):
                    raise ValueError("Factory story date_label must be non-empty text.")
            if "eyebrow" in section and not isinstance(section["eyebrow"],str):
                raise ValueError("factory-story eyebrow must be text.")
        if kind=="editorial-showcase":
            source=section.get("source")
            validate_brand_source(source,site_root)
            if not isinstance(section.get("intro"),str) or not section["intro"].strip():
                raise ValueError("editorial-showcase requires a non-empty intro.")
            if "lead" in section and (not isinstance(section["lead"],str) or not section["lead"].strip()):
                raise ValueError("editorial-showcase lead must be non-empty text when supplied.")
            if "eyebrow" in section and not isinstance(section["eyebrow"],str):
                raise ValueError("editorial-showcase eyebrow must be text.")
            image=section.get("image")
            if not isinstance(image,dict):
                raise ValueError("editorial-showcase requires a primary image object.")
            safe_url(image.get("src"),image=True)
            if not isinstance(image.get("alt"),str) or not image["alt"].strip():
                raise ValueError("editorial-showcase primary image requires meaningful alt text.")
            if section.get("image_fit","cover") not in {"cover","contain"}:
                raise ValueError("editorial-showcase image_fit must be cover or contain.")
            variant=section.get("variant","asymmetric")
            if variant not in {"asymmetric","diptych","essay"}:
                raise ValueError("editorial-showcase variant must be asymmetric, diptych, or essay.")
            secondary=section.get("secondary_image")
            if variant=="diptych" and not isinstance(secondary,dict):
                raise ValueError("editorial-showcase diptych variant requires a secondary_image.")
            for image_data in (secondary,):
                if image_data is not None:
                    if not isinstance(image_data,dict):
                        raise ValueError("Editorial showcase secondary image must be an object.")
                    safe_url(image_data.get("src"),image=True)
                    if not isinstance(image_data.get("alt"),str) or not image_data["alt"].strip():
                        raise ValueError("Editorial showcase secondary image requires meaningful alt text.")
            blocks=section.get("blocks")
            if not isinstance(blocks,list) or not 2<=len(blocks)<=6:
                raise ValueError("editorial-showcase requires between two and six content blocks.")
            for block in blocks:
                if not isinstance(block,dict) or not all(isinstance(block.get(key),str) and block[key].strip() for key in ("title","body","source")):
                    raise ValueError("Each editorial-showcase block requires title, body, and source.")
                validate_brand_source(block["source"],site_root)
                block_image=block.get("image")
                if block_image is not None:
                    if not isinstance(block_image,dict):
                        raise ValueError("Editorial showcase block image must be an object.")
                    safe_url(block_image.get("src"),image=True)
                    if not isinstance(block_image.get("alt"),str) or not block_image["alt"].strip():
                        raise ValueError("Editorial showcase block images require meaningful alt text.")
        if kind=="media-showcase":
            if not isinstance(section.get("body"),str) or not section["body"].strip():
                raise ValueError("media-showcase requires non-empty body text.")
            image=section.get("image")
            if not isinstance(image,dict): raise ValueError("media-showcase requires an image object.")
            safe_url(image.get("src"),image=True)
            if not isinstance(image.get("alt"),str) or not image["alt"].strip():
                raise ValueError("media-showcase image requires meaningful alt text.")
            if section.get("image_side","start") not in {"start","end"}:
                raise ValueError("media-showcase image_side must be start or end.")
            if section.get("image_fit","cover") not in {"cover","contain"}:
                raise ValueError("media-showcase image_fit must be cover or contain.")
            if "eyebrow" in section and not isinstance(section["eyebrow"],str):
                raise ValueError("media-showcase eyebrow must be text.")
            source=section.get("source")
            validate_brand_source(source,site_root)
            highlights=section.get("highlights",[])
            if not isinstance(highlights,list) or len(highlights)>4:
                raise ValueError("media-showcase supports up to four highlights.")
            for item in highlights:
                if not isinstance(item,dict) or not all(isinstance(item.get(key),str) and item[key].strip() for key in ("title","body")):
                    raise ValueError("Each media-showcase highlight requires a title and body.")
            if bool(section.get("href")) != bool(section.get("cta_label")):
                raise ValueError("media-showcase href and cta_label must be provided together.")
            if section.get("href"):
                safe_url(section["href"])
            if section.get("cta_label") is not None and (not isinstance(section["cta_label"],str) or not section["cta_label"].strip()):
                raise ValueError("media-showcase cta_label must be non-empty text.")
        if kind=="split":
            if not isinstance(section.get("body"),str) or not section["body"].strip():
                raise ValueError("split requires non-empty body text.")
            image=section.get("image")
            if not isinstance(image,dict): raise ValueError("split requires an image object.")
            safe_url(image.get("src"),image=True)
            if not isinstance(image.get("alt"),str) or not image["alt"].strip():
                raise ValueError("split image requires meaningful non-empty alt text.")
            if section.get("image_side","right") not in {"left","right"}:
                raise ValueError("split image_side must be left or right.")
        if kind=="steps":
            items=section.get("items")
            if not isinstance(items,list) or len(items)<2:
                raise ValueError("steps requires at least two items.")
            for item in items:
                if not isinstance(item,dict) or not all(isinstance(item.get(k),str) and item[k].strip() for k in ("title","body")):
                    raise ValueError("Each step requires a title and body.")
        if kind=="accordion":
            items=section.get("items")
            if not isinstance(items,list) or not items:
                raise ValueError("accordion requires at least one item.")
            for item in items:
                if not isinstance(item,dict) or not all(isinstance(item.get(k),str) and item[k].strip() for k in ("title","body")):
                    raise ValueError("Each accordion item requires a title and body.")
        if kind=="gallery":
            items=section.get("items")
            if not isinstance(items,list) or len(items)<2:
                raise ValueError("gallery requires at least two images.")
            for item in items:
                if not isinstance(item,dict): raise ValueError("Each gallery item must be an object.")
                safe_url(item.get("src"),image=True)
                if not isinstance(item.get("alt"),str) or not item["alt"].strip():
                    raise ValueError("Every gallery image requires meaningful alt text.")
                if "caption" in item and not isinstance(item["caption"],str):
                    raise ValueError("Gallery captions must be strings.")
        if kind=="group":
            children=section.get("children")
            if not isinstance(children,list) or not children:
                raise ValueError("group requires at least one child component.")
            if len(children)>12:
                raise ValueError("group supports at most twelve child components.")
            allowed_children=SAFE_TAGS-{"hero","group"}
            for child in children:
                if not isinstance(child,dict) or child.get("type") not in allowed_children:
                    raise ValueError("group children must be supported non-hero components; nested groups and hero are not allowed.")
                validate_spec({"title":"Nested component validation","sections":[
                    {"type":"hero","heading":"Validation root"},child]},page_name,site_root)
                for placement_key in ("column_span","row_span","mobile_order"):
                    placement=child.get(placement_key)
                    if placement is not None and (
                        not isinstance(placement,int) or isinstance(placement,bool) or not 1<=placement<=12
                    ):
                        raise ValueError(f"group child {placement_key} must be an integer from one to twelve.")
            if section.get("layout","grid") not in {"grid","stack"}:
                raise ValueError("group layout must be grid or stack.")
            columns=section.get("columns",2)
            if not isinstance(columns,int) or isinstance(columns,bool) or not 1<=columns<=4:
                raise ValueError("group columns must be an integer from one to four.")
            layout=section.get("layout","grid")
            for child in children:
                if any(key in child for key in ("column_span","row_span","mobile_order")):
                    if layout!="grid":
                        raise ValueError("Grid child placement properties are only supported in grid groups.")
                    if child.get("column_span",1)>columns:
                        raise ValueError("A child column_span cannot exceed the group column count.")
            weights=section.get("column_weights")
            if weights is not None:
                if layout!="grid":
                    raise ValueError("column_weights is only supported for grid groups.")
                if not isinstance(weights,list) or len(weights)!=columns or any(
                    not isinstance(weight,int) or isinstance(weight,bool) or not 1<=weight<=4
                    for weight in weights
                ):
                    raise ValueError("column_weights must contain one integer from one to four for each grid column.")
        if kind=="tabs":
            items=section.get("items")
            if not isinstance(items,list) or len(items)<2:
                raise ValueError("tabs requires at least two panels.")
            for item in items:
                if not isinstance(item,dict) or not isinstance(item.get("title"),str) or not item["title"].strip() or not isinstance(item.get("body"),str) or not item["body"].strip():
                    raise ValueError("Each tab requires a non-empty title and body.")
        if kind=="comparison":
            columns=section.get("columns")
            label_column=section.get("label_column","Feature")
            if not isinstance(label_column,str) or not label_column.strip():
                raise ValueError("comparison label_column must be non-empty text.")
            rows=section.get("rows")
            if not isinstance(columns,list) or len(columns)<2 or len(columns)>5:
                raise ValueError("comparison requires between two and five columns.")
            if any(not isinstance(c,str) or not c.strip() for c in columns):
                raise ValueError("Comparison column names must be non-empty strings.")
            if not isinstance(rows,list) or not rows:
                raise ValueError("comparison requires at least one row.")
            for row in rows:
                if not isinstance(row,dict) or not isinstance(row.get("label"),str) or not row["label"].strip():
                    raise ValueError("Each comparison row requires a label.")
                values=row.get("values")
                if not isinstance(values,list) or len(values)!=len(columns) or any(not isinstance(v,str) for v in values):
                    raise ValueError("Each comparison row must have one text value per column.")
        if kind=="cards":
            items=section.get("items")
            if not isinstance(items,list) or not 2<=len(items)<=12:
                raise ValueError("cards requires between two and twelve items.")
            if section.get("layout","grid") not in {"grid","stack"}:
                raise ValueError("cards layout must be grid or stack.")
            columns=section.get("columns",3)
            if not isinstance(columns,int) or isinstance(columns,bool) or not 2<=columns<=4:
                raise ValueError("cards columns must be an integer from two to four.")
            for item in items:
                if not isinstance(item,dict) or not all(isinstance(item.get(key),str) and item[key].strip() for key in ("title","body")):
                    raise ValueError("Each card requires a title and body.")
                if "eyebrow" in item and not isinstance(item["eyebrow"],str):
                    raise ValueError("Card eyebrow must be text.")
                if item.get("image") is not None:
                    image=item["image"]
                    if not isinstance(image,dict): raise ValueError("Card image must be an object.")
                    safe_url(image.get("src"),image=True)
                    if not isinstance(image.get("alt"),str) or not image["alt"].strip():
                        raise ValueError("Card images require meaningful alt text.")
                if bool(item.get("href")) != bool(item.get("cta_label")):
                    raise ValueError("Card href and cta_label must be provided together.")
                if item.get("href"): safe_url(item["href"])
                if item.get("cta_label") is not None and not isinstance(item["cta_label"],str):
                    raise ValueError("Card cta_label must be text.")
        if kind=="stats":
            items=section.get("items")
            if not isinstance(items,list) or not 2<=len(items)<=8:
                raise ValueError("stats requires between two and eight items.")
            for item in items:
                if not isinstance(item,dict) or not all(isinstance(item.get(key),str) and item[key].strip() for key in ("value","label","source")):
                    raise ValueError("Each stat requires value, label, and a docs-brand source path.")
                if "detail" in item and not isinstance(item["detail"],str):
                    raise ValueError("Stat detail must be text.")
                validate_brand_source(item["source"],site_root)
        if kind=="logo-cloud":
            items=section.get("items")
            if not isinstance(items,list) or not 2<=len(items)<=24:
                raise ValueError("logo-cloud requires between two and twenty-four items.")
            for item in items:
                if not isinstance(item,dict) or not all(isinstance(item.get(key),str) and item[key].strip() for key in ("name","src","alt")):
                    raise ValueError("Each logo requires a name, image src, and meaningful alt text.")
                safe_url(item["src"],image=True)
                if item.get("href"): safe_url(item["href"])
        if kind=="testimonials":
            items=section.get("items")
            if not isinstance(items,list) or not 1<=len(items)<=12:
                raise ValueError("testimonials requires between one and twelve items.")
            for item in items:
                if not isinstance(item,dict) or not all(isinstance(item.get(key),str) and item[key].strip() for key in ("quote","source")):
                    raise ValueError("Each testimonial requires a quote and a docs-brand source path.")
                if "author" in item and not isinstance(item["author"],str):
                    raise ValueError("Testimonial author must be text.")
                if "role" in item and not isinstance(item["role"],str):
                    raise ValueError("Testimonial role must be text.")
                validate_brand_source(item["source"],site_root)
        if kind=="product-showcase":
            items=section.get("items")
            if not isinstance(items,list) or not 1<=len(items)<=12:
                raise ValueError("product-showcase requires between one and twelve products.")
            for item in items:
                if not isinstance(item,dict) or not all(isinstance(item.get(key),str) and item[key].strip() for key in ("name","description","source")):
                    raise ValueError("Each product requires a name, description, and docs-brand source path.")
                validate_brand_source(item["source"],site_root)
                image=item.get("image")
                if image is not None:
                    if not isinstance(image,dict): raise ValueError("Product image must be an object.")
                    safe_url(image.get("src"),image=True)
                    if not isinstance(image.get("alt"),str) or not image["alt"].strip():
                        raise ValueError("Product images require meaningful alt text.")
                features=item.get("features",[])
                if not isinstance(features,list) or any(not isinstance(feature,str) or not feature.strip() for feature in features):
                    raise ValueError("Product features must be a list of non-empty strings.")
                if len(features)>10: raise ValueError("A product supports at most ten feature bullets.")
                if bool(item.get("href")) != bool(item.get("cta_label")):
                    raise ValueError("Product href and cta_label must be provided together.")
                if item.get("href"): safe_url(item["href"])
        if kind=="technical-showcase":
            items=section.get("items")
            if not isinstance(items,list) or not 2<=len(items)<=16:
                raise ValueError("technical-showcase requires between two and sixteen specifications.")
            variant=section.get("variant","grid")
            if variant not in {"grid","table","split"}:
                raise ValueError("technical-showcase variant must be grid, table, or split.")
            for item in items:
                if not isinstance(item,dict) or not all(isinstance(item.get(key),str) and item[key].strip() for key in ("label","value","source")):
                    raise ValueError("Each technical specification requires label, value, and a docs-brand source path.")
                validate_brand_source(item["source"],site_root)
                for optional in ("unit","note"):
                    if optional in item and not isinstance(item[optional],str):
                        raise ValueError(f"Technical specification {optional} must be text.")
            image=section.get("image")
            if image is not None:
                if not isinstance(image,dict): raise ValueError("Technical showcase image must be an object.")
                safe_url(image.get("src"),image=True)
                if not isinstance(image.get("alt"),str) or not image["alt"].strip():
                    raise ValueError("Technical showcase images require meaningful alt text.")
            if variant=="split" and image is None:
                raise ValueError("technical-showcase split variant requires an image.")
            if section.get("image_fit","cover") not in {"cover","contain"}:
                raise ValueError("technical-showcase image_fit must be cover or contain.")
        if kind=="feature-grid":
            items=section.get("items")
            if not isinstance(items,list) or not items: raise ValueError("feature-grid requires items.")
            for item in items:
                if not isinstance(item,dict) or not all(isinstance(item.get(k),str) and item[k].strip() for k in ("title","body")):
                    raise ValueError("Each feature requires a title and body.")
        if kind=="image":
            safe_url(section.get("src"),image=True)
            if not isinstance(section.get("alt"),str) or not section["alt"].strip():
                raise ValueError("Images require meaningful non-empty alt text.")
        if kind in {"hero","cta"} and section.get("href"):
            safe_url(section["href"])
    claims=spec.get("claims",[])
    if not isinstance(claims,list): raise ValueError("claims must be an array.")
    root=Path(site_root).resolve() if site_root else None
    if claims and root is None:
        raise ValueError("A configured site root is required to verify docs-brand claim sources.")
    for claim in claims:
        if not isinstance(claim,dict) or not isinstance(claim.get("text"),str) or not claim["text"].strip():
            raise ValueError("Each claim requires non-empty text.")
        sources=claim.get("sources")
        if not isinstance(sources,list) or not sources: raise ValueError(f"Claim has no source: {claim.get('text','')}")
        for source in sources:
            normalized=source.replace("\\","/") if isinstance(source,str) else ""
            if (not isinstance(source,str) or not normalized or normalized.startswith("/") or
                re.match(r"^[A-Za-z]:",normalized) or ".." in Path(normalized).parts):
                raise ValueError("Claim source must be a relative docs-brand path.")
            docs_root=(root/"docs-brand").resolve()
            candidate=(docs_root/normalized).resolve()
            try: candidate.relative_to(docs_root)
            except ValueError: raise ValueError("Claim source resolves outside docs-brand.")
            if not candidate.is_file():
                raise ValueError(f"Claim source not found in docs-brand: {source}")
    tokens=spec.get("design_tokens",{})
    if not isinstance(tokens,dict): raise ValueError("design_tokens must be an object.")
    design={"content_width_px":1200,"corner_radius_px":8,"grid_gap_px":20,
            "font_size_px":16,"line_height":1.75,
            "color_primary":"#2457a6","color_on_primary":"#ffffff",
            "color_text":"#20242a","color_surface":"#ffffff",
            "color_muted":"#68717d","color_border":"#d9dee5",
            "font_family":"Arial, sans-serif"}
    for key in ("content_width_px","corner_radius_px","grid_gap_px","font_size_px"):
        value=tokens.get(key,design[key])
        if not isinstance(value,int) or isinstance(value,bool):
            raise ValueError(f"design_tokens.{key} must be an integer.")
        design[key]=value
    if not 960<=design["content_width_px"]<=1600: raise ValueError("content_width_px must be between 960 and 1600.")
    if not 0<=design["corner_radius_px"]<=32: raise ValueError("corner_radius_px must be between 0 and 32.")
    if not 8<=design["grid_gap_px"]<=48: raise ValueError("grid_gap_px must be between 8 and 48.")
    if not 12<=design["font_size_px"]<=22: raise ValueError("font_size_px must be between 12 and 22.")
    line_height=tokens.get("line_height",design["line_height"])
    if not isinstance(line_height,(int,float)) or isinstance(line_height,bool) or not 1.3<=line_height<=2.2:
        raise ValueError("design_tokens.line_height must be between 1.3 and 2.2.")
    design["line_height"]=line_height
    for key in ("color_primary","color_on_primary","color_text","color_surface","color_muted","color_border"):
        value=tokens.get(key,design[key])
        if not isinstance(value,str) or not re.fullmatch(r"#[0-9a-fA-F]{6}",value):
            raise ValueError(f"design_tokens.{key} must be a six-digit hexadecimal color.")
        design[key]=value.lower()
    font_family=tokens.get("font_family",design["font_family"])
    if not isinstance(font_family,str) or not re.fullmatch(r"[A-Za-z0-9 ,_-]{1,120}",font_family):
        raise ValueError("design_tokens.font_family contains unsupported characters.")
    design["font_family"]=font_family
    description=spec.get("description","")
    canonical=spec.get("canonical","")
    robots=spec.get("robots","index,follow")
    og_image=spec.get("og_image","")
    alternates=spec.get("alternates",[])
    if not isinstance(description,str) or not isinstance(canonical,str) or not isinstance(robots,str):
        raise ValueError("description, canonical and robots must be strings.")
    if canonical: safe_url(canonical,image=True)
    allowed_robots={"index,follow","noindex,follow","index,nofollow","noindex,nofollow"}
    if robots.replace(" ","").lower() not in allowed_robots:
        raise ValueError("robots must be one of the four explicit index/follow combinations.")
    if og_image: safe_url(og_image,image=True)
    if not isinstance(alternates,list): raise ValueError("alternates must be a list.")
    for alternate in alternates:
        if not isinstance(alternate,dict) or not isinstance(alternate.get("lang"),str):
            raise ValueError("Each alternate requires a language and URL.")
        if not re.fullmatch(r"[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*",alternate["lang"]):
            raise ValueError("Invalid alternate language tag.")
        safe_url(alternate.get("href"),image=True)
    compiled_claims=list(claims)
    for section in sections:
        if not isinstance(section,dict):
            continue
        if section.get("type")=="stats":
            for item in section.get("items",[]):
                compiled_claims.append({"text":f'{item["value"]} — {item["label"]}',
                    "sources":[item["source"]],"kind":"stat"})
        elif section.get("type")=="testimonials":
            for item in section.get("items",[]):
                compiled_claims.append({"text":item["quote"],"sources":[item["source"]],
                    "kind":"testimonial"})
        elif section.get("type")=="product-showcase":
            for item in section.get("items",[]):
                compiled_claims.append({"text":f'{item["name"]}: {item["description"]}',
                    "sources":[item["source"]],"kind":"product"})
        elif section.get("type")=="media-showcase":
            summary=f'{section["heading"]}: {section["body"]}'
            highlights="; ".join(f'{item["title"]}: {item["body"]}' for item in section.get("highlights",[]))
            compiled_claims.append({"text":summary+("; "+highlights if highlights else ""),
                "sources":[section["source"]],"kind":"media-showcase"})
        elif section.get("type")=="factory-story":
            compiled_claims.append({"text":f'{section["heading"]}: {section.get("intro","")}',
                "sources":[section["source"]],"kind":"factory-story-intro"})
            for index,chapter in enumerate(section.get("chapters",[]),1):
                compiled_claims.append({"text":f'{index}. {chapter["title"]}: {chapter["body"]}',
                    "sources":[chapter["source"]],"kind":"factory-story-chapter"})
        elif section.get("type")=="editorial-showcase":
            compiled_claims.append({"text":f'{section["heading"]}: {section["intro"]}',
                "sources":[section["source"]],"kind":"editorial-showcase-intro"})
            for index,block in enumerate(section.get("blocks",[]),1):
                compiled_claims.append({"text":f'{index}. {block["title"]}: {block["body"]}',
                    "sources":[block["source"]],"kind":"editorial-showcase-block"})
        elif section.get("type")=="technical-showcase":
            for item in section.get("items",[]):
                text_value=f'{item["label"]}: {item["value"]}'
                if item.get("unit"): text_value+=f' {item["unit"]}'
                if item.get("note"): text_value+=f' ({item["note"]})'
                compiled_claims.append({"text":text_value,"sources":[item["source"]],"kind":"technical-specification"})
    return {"title":title.strip(),"lang":lang,"dir":direction,"description":description,
            "canonical":canonical,"robots":robots.replace(" ","").lower(),"og_image":og_image,
            "alternates":alternates,"sections":sections,"claims":compiled_claims,"design_tokens":design}
def render_section(section, prefix, index):
    kind=section["type"]; heading=esc(section["heading"]); body=esc(section.get("body",""))
    classes=f"{prefix}__section {prefix}__section--{kind}"
    appearance_class=f" {prefix}__section--appearance-{index}" if section.get("appearance") else ""
    variant_class=f" {prefix}__section--variant-{section['variant']}" if section.get("variant") else ""
    out=[f'<section class="{classes}{appearance_class}{variant_class}" id="{prefix}-section-{index}">']
    if kind=="hero":
        if section.get("eyebrow"): out.append(f'<p class="{prefix}__eyebrow">{esc(section["eyebrow"])}</p>')
        out.append(f'<div class="{prefix}__hero-copy"><h1>{heading}</h1>')
        if body: out.append(f'<p>{body}</p>')
        if section.get("href") and section.get("cta_label"):
            out.append(f'<a class="{prefix}__button" href="{esc(safe_url(section["href"]))}">{esc(section["cta_label"])}</a>')
        out.append("</div>")
        if section.get("image"):
            image=section["image"]
            safe_url(image.get("src"),image=True)
            if not isinstance(image.get("alt"),str) or not image["alt"].strip(): raise ValueError("Hero image requires alt text.")
            out.append(f'<img class="{prefix}__hero-image" src="{esc(image["src"])}" alt="{esc(image["alt"])}" loading="eager" fetchpriority="high">')
    elif kind=="prose":
        out.append(f"<h2>{heading}</h2>")
        paragraphs=section.get("paragraphs") or ([section["body"]] if section.get("body") else [])
        out.extend(f"<p>{esc(p)}</p>" for p in paragraphs if isinstance(p,str) and p.strip())
    elif kind=="media-showcase":
        side=section.get("image_side","start")
        out.append(f'<div class="{prefix}__media-showcase {prefix}__media-showcase--image-{side}">')
        image=section["image"]
        fit_class=f" {prefix}__media-showcase-media--contain" if section.get("image_fit","cover")=="contain" else ""
        out.append(f'<figure class="{prefix}__media-showcase-media{fit_class}"><img src="{esc(safe_url(image["src"],image=True))}" alt="{esc(image["alt"])}" loading="lazy" decoding="async"></figure>')
        out.append(f'<div class="{prefix}__media-showcase-copy">')
        if section.get("eyebrow"): out.append(f'<p class="{prefix}__eyebrow">{esc(section["eyebrow"])}</p>')
        out.append(f'<h2>{heading}</h2><p>{body}</p>')
        if section.get("highlights"):
            out.append(f'<ul class="{prefix}__media-showcase-highlights">')
            for item in section["highlights"]:
                out.append(f'<li><strong>{esc(item["title"])}</strong><span>{esc(item["body"])}</span></li>')
            out.append("</ul>")
        if section.get("href"):
            out.append(f'<a class="{prefix}__button" href="{esc(safe_url(section["href"]))}">{esc(section["cta_label"])}</a>')
        out.append("</div></div>")
    elif kind=="split":
        image=section["image"]
        image_class=f"{prefix}__split-image--{section.get('image_side','right')}"
        out.append(f'<div class="{prefix}__split {image_class}">')
        out.append(f'<div class="{prefix}__split-copy"><h2>{heading}</h2><p>{body}</p></div>')
        out.append(f'<img src="{esc(safe_url(image["src"],image=True))}" alt="{esc(image["alt"])}" loading="lazy" decoding="async">')
        out.append("</div>")
    elif kind=="steps":
        out.append(f"<h2>{heading}</h2><ol class=\"{prefix}__steps\">")
        for item in section["items"]:
            out.append(f'<li class="{prefix}__step"><h3>{esc(item["title"])}</h3><p>{esc(item["body"])}</p></li>')
        out.append("</ol>")
    elif kind=="accordion":
        out.append(f"<h2>{heading}</h2><div class=\"{prefix}__accordion\">")
        for item in section["items"]:
            out.append(f'<details class="{prefix}__accordion-item"><summary>{esc(item["title"])}</summary><div class="{prefix}__accordion-body"><p>{esc(item["body"])}</p></div></details>')
        out.append("</div>")
    elif kind=="gallery":
        out.append(f'<h2>{heading}</h2><div class="{prefix}__gallery">')
        for item in section["items"]:
            out.append('<figure class="'+prefix+'__gallery-item">')
            out.append(f'<img src="{esc(safe_url(item["src"],image=True))}" alt="{esc(item["alt"])}" loading="lazy" decoding="async">')
            if item.get("caption"): out.append(f'<figcaption>{esc(item["caption"])}</figcaption>')
            out.append("</figure>")
        out.append("</div>")
    elif kind=="group":
        layout=section.get("layout","grid")
        columns=section.get("columns",2)
        weights=section.get("column_weights")
        weight_class=f" {prefix}__group--weights-{index}" if weights else ""
        out.append(f'<h2>{heading}</h2><div class="{prefix}__group {prefix}__group--{layout} {prefix}__group--cols-{columns}{weight_class}">')
        for child_index,child in enumerate(section["children"],1):
            out.append(render_section(child,prefix,f"{index}-{child_index}"))
        out.append("</div>")
    elif kind=="tabs":
        tabs_id=f"{prefix}-tabs-{index}"
        out.append(f'<h2>{heading}</h2><div class="{prefix}__tabs" data-tabs="{tabs_id}">')
        out.append(f'<div class="{prefix}__tab-list" role="tablist" aria-label="{heading}">')
        for tab_index,item in enumerate(section["items"]):
            tab_id=f"{tabs_id}-tab-{tab_index+1}"
            panel_id=f"{tabs_id}-panel-{tab_index+1}"
            selected="true" if tab_index==0 else "false"
            tabindex="0" if tab_index==0 else "-1"
            out.append(f'<button class="{prefix}__tab" type="button" role="tab" id="{tab_id}" aria-controls="{panel_id}" aria-selected="{selected}" tabindex="{tabindex}">{esc(item["title"])}</button>')
        out.append("</div>")
        for tab_index,item in enumerate(section["items"]):
            tab_id=f"{tabs_id}-tab-{tab_index+1}"
            panel_id=f"{tabs_id}-panel-{tab_index+1}"
            hidden="" if tab_index==0 else " hidden"
            out.append(f'<section class="{prefix}__tab-panel" role="tabpanel" id="{panel_id}" aria-labelledby="{tab_id}" tabindex="0"{hidden}><p>{esc(item["body"])}</p></section>')
        out.append("</div>")
    elif kind=="comparison":
        columns=section["columns"]
        out.append(f'<h2>{heading}</h2><div class="{prefix}__table-wrap"><table class="{prefix}__comparison"><thead><tr><th scope="col">{esc(section.get("label_column","Feature"))}</th>')
        for column in columns: out.append(f'<th scope="col">{esc(column)}</th>')
        out.append("</tr></thead><tbody>")
        for row in section["rows"]:
            out.append(f'<tr><th scope="row">{esc(row["label"])}</th>')
            for value in row["values"]: out.append(f'<td>{esc(value)}</td>')
            out.append("</tr>")
        out.append("</tbody></table></div>")
    elif kind=="cards":
        layout=section.get("layout","grid")
        columns=section.get("columns",3)
        out.append(f'<h2>{heading}</h2><div class="{prefix}__cards {prefix}__cards--{layout} {prefix}__cards--cols-{columns}">')
        for item in section["items"]:
            out.append(f'<article class="{prefix}__card">')
            if item.get("image"):
                image=item["image"]
                out.append(f'<img class="{prefix}__card-image" src="{esc(safe_url(image["src"],image=True))}" alt="{esc(image["alt"])}" loading="lazy" decoding="async">')
            out.append(f'<div class="{prefix}__card-content">')
            if item.get("eyebrow"): out.append(f'<p class="{prefix}__card-eyebrow">{esc(item["eyebrow"])}</p>')
            out.append(f'<h3>{esc(item["title"])}</h3><p>{esc(item["body"])}</p>')
            if item.get("href"):
                out.append(f'<a class="{prefix}__card-link" href="{esc(safe_url(item["href"]))}">{esc(item["cta_label"])}</a>')
            out.append("</div></article>")
        out.append("</div>")
    elif kind=="stats":
        out.append(f'<h2>{heading}</h2><dl class="{prefix}__stats">')
        for item in section["items"]:
            out.append(f'<div class="{prefix}__stat"><dt>{esc(item["label"])}</dt><dd><strong>{esc(item["value"])}</strong>')
            if item.get("detail"): out.append(f'<span>{esc(item["detail"])}</span>')
            out.append("</dd></div>")
        out.append("</dl>")
    elif kind=="logo-cloud":
        out.append(f'<h2>{heading}</h2><ul class="{prefix}__logo-cloud">')
        for item in section["items"]:
            out.append("<li>")
            logo=f'<img src="{esc(safe_url(item["src"],image=True))}" alt="{esc(item["alt"])}" loading="lazy" decoding="async">'
            if item.get("href"): logo=f'<a href="{esc(safe_url(item["href"]))}" aria-label="{esc(item["name"])}">{logo}</a>'
            out.append(logo)
            out.append(f'<span>{esc(item["name"])}</span></li>')
        out.append("</ul>")
    elif kind=="testimonials":
        out.append(f'<h2>{heading}</h2><div class="{prefix}__testimonials">')
        for item in section["items"]:
            out.append(f'<figure class="{prefix}__testimonial"><blockquote><p>{esc(item["quote"])}</p></blockquote>')
            if item.get("author") or item.get("role"):
                out.append("<figcaption>")
                if item.get("author"): out.append(f'<cite>{esc(item["author"])}</cite>')
                if item.get("role"): out.append(f'<span>{esc(item["role"])}</span>')
                out.append("</figcaption>")
            out.append("</figure>")
        out.append("</div>")
    elif kind=="product-showcase":
        out.append(f'<h2>{heading}</h2><div class="{prefix}__products">')
        for item in section["items"]:
            out.append(f'<article class="{prefix}__product">')
            if item.get("image"):
                image=item["image"]
                out.append(f'<img class="{prefix}__product-image" src="{esc(safe_url(image["src"],image=True))}" alt="{esc(image["alt"])}" loading="lazy" decoding="async">')
            out.append(f'<div class="{prefix}__product-content"><h3>{esc(item["name"])}</h3><p>{esc(item["description"])}</p>')
            if item.get("features"):
                out.append("<ul>")
                for feature in item["features"]: out.append(f"<li>{esc(feature)}</li>")
                out.append("</ul>")
            if item.get("href"):
                out.append(f'<a class="{prefix}__product-link" href="{esc(safe_url(item["href"]))}">{esc(item["cta_label"])}</a>')
            out.append("</div></article>")
        out.append("</div>")
    elif kind=="editorial-showcase":
        out.append(f'<h2>{heading}</h2>')
        variant=section.get("variant","asymmetric")
        out.append(f'<div class="{prefix}__editorial-layout {prefix}__editorial-layout--{variant}">')
        out.append(f'<div class="{prefix}__editorial-opening">')
        if section.get("eyebrow"): out.append(f'<p class="{prefix}__eyebrow">{esc(section["eyebrow"])}</p>')
        if section.get("lead"): out.append(f'<p class="{prefix}__editorial-lead">{esc(section["lead"])}</p>')
        out.append(f'<p class="{prefix}__editorial-intro">{esc(section["intro"])}</p></div>')
        image=section["image"]
        fit_class=f" {prefix}__editorial-image--contain" if section.get("image_fit","cover")=="contain" else ""
        out.append(f'<figure class="{prefix}__editorial-image{fit_class}"><img src="{esc(safe_url(image["src"],image=True))}" alt="{esc(image["alt"])}" loading="lazy" decoding="async"></figure>')
        if section.get("secondary_image"):
            secondary=section["secondary_image"]
            out.append(f'<figure class="{prefix}__editorial-secondary"><img src="{esc(safe_url(secondary["src"],image=True))}" alt="{esc(secondary["alt"])}" loading="lazy" decoding="async"></figure>')
        out.append(f'<div class="{prefix}__editorial-blocks">')
        for block_index,block in enumerate(section["blocks"],1):
            out.append(f'<article class="{prefix}__editorial-block"><span class="{prefix}__editorial-index" aria-hidden="true">{block_index:02d}</span><div><h3>{esc(block["title"])}</h3><p>{esc(block["body"])}</p></div>')
            if block.get("image"):
                block_image=block["image"]
                out.append(f'<figure class="{prefix}__editorial-block-media"><img src="{esc(safe_url(block_image["src"],image=True))}" alt="{esc(block_image["alt"])}" loading="lazy" decoding="async"></figure>')
            out.append("</article>")
        out.append("</div></div>")
    elif kind=="factory-story":
        out.append(f'<h2>{heading}</h2>')
        if section.get("eyebrow"): out.append(f'<p class="{prefix}__eyebrow">{esc(section["eyebrow"])}</p>')
        if section.get("intro"): out.append(f'<p class="{prefix}__factory-intro">{esc(section["intro"])}</p>')
        image=section["image"]
        fit_class=f" {prefix}__factory-hero-media--contain" if section.get("image_fit","cover")=="contain" else ""
        out.append(f'<figure class="{prefix}__factory-hero-media{fit_class}"><img src="{esc(safe_url(image["src"],image=True))}" alt="{esc(image["alt"])}" loading="lazy" decoding="async"></figure>')
        list_class=f'{prefix}__factory-chapters {prefix}__factory-chapters--{section.get("variant","timeline")}'
        out.append(f'<ol class="{list_class}">')
        for index,chapter in enumerate(section["chapters"],1):
            out.append(f'<li class="{prefix}__factory-chapter">')
            if chapter.get("date_label"): out.append(f'<p class="{prefix}__factory-date">{esc(chapter["date_label"])}</p>')
            out.append(f'<h3>{esc(chapter["title"])}</h3><p>{esc(chapter["body"])}</p>')
            if chapter.get("image"):
                chapter_image=chapter["image"]
                out.append(f'<figure class="{prefix}__factory-chapter-media"><img src="{esc(safe_url(chapter_image["src"],image=True))}" alt="{esc(chapter_image["alt"])}" loading="lazy" decoding="async"></figure>')
            out.append("</li>")
        out.append("</ol>")
    elif kind=="technical-showcase":
        out.append(f'<h2>{heading}</h2>')
        if body: out.append(f'<p class="{prefix}__technical-intro">{body}</p>')
        image=section.get("image")
        if section.get("variant","grid")=="table":
            out.append(f'<div class="{prefix}__technical-table-wrap"><table class="{prefix}__technical-table"><tbody>')
            for item in section["items"]:
                value=esc(item["value"])+(f' {esc(item["unit"])}' if item.get("unit") else "")
                note=f'<small>{esc(item["note"])}</small>' if item.get("note") else ""
                out.append(f'<tr><th scope="row">{esc(item["label"])}</th><td><strong>{value}</strong>{note}</td></tr>')
            out.append("</tbody></table></div>")
        elif section.get("variant","grid")=="split":
            fit_class=f" {prefix}__technical-media--contain" if section.get("image_fit","cover")=="contain" else ""
            out.append(f'<div class="{prefix}__technical-split"><figure class="{prefix}__technical-media{fit_class}"><img src="{esc(safe_url(image["src"],image=True))}" alt="{esc(image["alt"])}" loading="lazy" decoding="async"></figure>')
            out.append(f'<dl class="{prefix}__technical-grid">')
            for item in section["items"]:
                value=esc(item["value"])+(f' {esc(item["unit"])}' if item.get("unit") else "")
                note=f'<small>{esc(item["note"])}</small>' if item.get("note") else ""
                out.append(f'<div class="{prefix}__technical-item"><dt>{esc(item["label"])}</dt><dd>{value}{note}</dd></div>')
            out.append("</dl></div>")
        else:
            out.append(f'<dl class="{prefix}__technical-grid">')
            for item in section["items"]:
                value=esc(item["value"])+(f' {esc(item["unit"])}' if item.get("unit") else "")
                note=f'<small>{esc(item["note"])}</small>' if item.get("note") else ""
                out.append(f'<div class="{prefix}__technical-item"><dt>{esc(item["label"])}</dt><dd>{value}{note}</dd></div>')
            out.append("</dl>")
    elif kind=="feature-grid":
        out.append(f"<h2>{heading}</h2><div class=\"{prefix}__grid\">")
        for item in section["items"]:
            out.append(f'<article class="{prefix}__feature"><h3>{esc(item["title"])}</h3><p>{esc(item["body"])}</p></article>')
        out.append("</div>")
    elif kind=="image":
        out.append(f"<h2>{heading}</h2><figure><img src=\"{esc(safe_url(section['src'],image=True))}\" alt=\"{esc(section['alt'])}\" loading=\"lazy\" decoding=\"async\">")
        if section.get("caption"): out.append(f"<figcaption>{esc(section['caption'])}</figcaption>")
        out.append("</figure>")
    elif kind=="cta":
        out.append(f"<h2>{heading}</h2>")
        if body: out.append(f"<p>{body}</p>")
        if section.get("href") and section.get("cta_label"):
            out.append(f'<a class="{prefix}__button" href="{esc(safe_url(section["href"]))}">{esc(section["cta_label"])}</a>')
    out.append("</section>")
    return "\n".join(out)
def build_page(output_dir, page_name, spec_path, site_root="", approval_path=None, preview=False):
    if Path(page_name).name!=page_name or not page_name.lower().endswith(".html"):
        raise SystemExit("Page name must be a simple HTML filename.")
    out=Path(output_dir).resolve(); pages=out/"pages"; page=pages/page_name
    try: page.resolve().relative_to(pages.resolve())
    except ValueError: raise SystemExit("Page target escapes output/pages.")
    if not page.is_file(): raise SystemExit(f"Page skeleton missing; run add-page first: {page}")
    try: raw=json.loads(Path(spec_path).read_text(encoding="utf-8-sig"))
    except (OSError,json.JSONDecodeError) as exc: raise SystemExit(f"Cannot read page specification: {exc}") from exc
    try: spec=validate_spec(raw,page_name,site_root)
    except ValueError as exc: raise SystemExit(str(exc)) from exc
    authorization = None
    if approval_path is None and not preview:
        raise SystemExit("Build blocked: explicit human approval is required. Preview compilation must be explicitly marked preview=True.")
    if approval_path is not None:
        from build_authorization import validate_build_authorization
        authorization = validate_build_authorization(out, page_name, spec_path, approval_path, site_root)
    current=page.read_text(encoding="utf-8-sig")
    if "<body>\n</body>" not in current or "<title></title>" not in current:
        raise SystemExit("Refusing to overwrite edited HTML. Build only into an untouched add-page skeleton.")
    stem=Path(page_name).stem
    prefix="page-"+slug_for(page_name)
    meta=[f'<!doctype html>','<html lang="'+esc(spec["lang"])+'" dir="'+spec["dir"]+'">','<head>',
      '  <meta charset="utf-8">','  <meta name="viewport" content="width=device-width, initial-scale=1">',
      f'  <title>{esc(spec["title"])}</title>']
    if spec["description"]:
        meta.append(f'  <meta name="description" content="{esc(spec["description"])}">')
        meta.append(f'  <meta property="og:description" content="{esc(spec["description"])}">')
    meta.append(f'  <meta name="robots" content="{esc(spec["robots"])}">')
    meta.append(f'  <meta property="og:title" content="{esc(spec["title"])}">')
    meta.append('  <meta property="og:type" content="website">')
    meta.append(f'  <meta name="twitter:card" content="{"summary_large_image" if spec["og_image"] else "summary"}">')
    meta.append(f'  <meta name="twitter:title" content="{esc(spec["title"])}">')
    if spec["description"]: meta.append(f'  <meta name="twitter:description" content="{esc(spec["description"])}">')
    if spec["canonical"]:
        meta.append(f'  <link rel="canonical" href="{esc(safe_url(spec["canonical"],image=True))}">')
        meta.append(f'  <meta property="og:url" content="{esc(spec["canonical"])}">')
    if spec["og_image"]:
        meta.append(f'  <meta property="og:image" content="{esc(spec["og_image"])}">')
        meta.append(f'  <meta name="twitter:image" content="{esc(spec["og_image"])}">')
    for alternate in spec["alternates"]:
        meta.append(f'  <link rel="alternate" hreflang="{esc(alternate["lang"])}" href="{esc(alternate["href"])}">')
    meta += ['</head>','<body>',f'<main class="{prefix}" id="{prefix}">']
    meta.extend(render_section(section,prefix,i) for i,section in enumerate(spec["sections"],1))
    meta += ['</main>','</body>','</html>','']
    tokens=spec["design_tokens"]
    css=f"""\n.{prefix} {{ --{prefix}-primary:{tokens["color_primary"]}; --{prefix}-on-primary:{tokens["color_on_primary"]}; --{prefix}-text:{tokens["color_text"]}; --{prefix}-surface:{tokens["color_surface"]}; --{prefix}-muted:{tokens["color_muted"]}; --{prefix}-border:{tokens["color_border"]}; width:min(calc(100% - 32px), {tokens["content_width_px"]}px); margin-inline:auto; color:var(--{prefix}-text); background:var(--{prefix}-surface); font-family:{tokens["font_family"]}; font-size:{tokens["font_size_px"]}px; line-height:{tokens["line_height"]}; }}\n.{prefix}__section {{ margin-block:clamp(32px, 6vw, 88px); }}\n.{prefix}__hero-copy {{ max-width:760px; }}\n.{prefix}__hero-copy h1 {{ margin:0 0 16px; line-height:1.2; }}\n.{prefix}__hero-copy p, .{prefix}__section > p {{ line-height:1.85; }}\n.{prefix}__hero-image {{ display:block; width:100%; height:auto; margin-block:24px; }}\n.{prefix}__grid {{ display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:{tokens["grid_gap_px"]}px; }}\n.{prefix}__feature {{ min-width:0; padding:20px; border:1px solid var(--{prefix}-border); border-radius:{tokens["corner_radius_px"]}px; }}
.{prefix}__cards {{ display:grid; gap:{tokens["grid_gap_px"]}px; }}
.{prefix}__section--variant-centered .{prefix}__hero-copy {{ max-width:760px; margin-inline:auto; text-align:center; }}
.{prefix}__section--variant-centered .{prefix}__hero-image {{ display:block; width:min(100%,1000px); margin:32px auto 0; }}
.{prefix}__section--variant-split {{ display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); align-items:center; gap:clamp(24px,5vw,72px); }}
.{prefix}__section--variant-split .{prefix}__hero-image {{ display:block; width:100%; margin:0; }}
.{prefix}__section--variant-minimal {{ padding-block:clamp(24px,4vw,48px); }}
.{prefix}__section--variant-editorial .{prefix}__card {{ border:0; border-radius:0; background:transparent; }}
.{prefix}__section--variant-editorial .{prefix}__card + .{prefix}__card {{ border-inline-start:1px solid var(--{prefix}-border); }}
.{prefix}__section--variant-compact .{prefix}__card-content {{ padding:12px; }}
.{prefix}__section--variant-compact .{prefix}__card-image {{ aspect-ratio:5/3; }}
.{prefix}__section--variant-inline .{prefix}__stat {{ border:0; border-radius:0; border-block-start:2px solid var(--{prefix}-border); padding:14px 0; }}
.{prefix}__section--variant-featured .{prefix}__stat {{ border-block-start:3px solid var(--{prefix}-primary); }}
.{prefix}__section--variant-featured .{prefix}__stat strong {{ font-size:clamp(2rem,4vw,3.5rem); }}
.{prefix}__section--variant-featured .{prefix}__testimonial {{ grid-column:1/-1; padding:clamp(28px,5vw,56px); border-inline-start:4px solid var(--{prefix}-primary); }}
.{prefix}__section--variant-minimal .{prefix}__testimonial {{ border:0; padding-inline:0; }}
.{prefix}__section--variant-horizontal .{prefix}__product {{ grid-template-columns:minmax(180px,40%) minmax(0,1fr); }}
.{prefix}__section--variant-horizontal .{prefix}__product-image {{ height:100%; min-height:180px; aspect-ratio:auto; }}
.{prefix}__section--variant-image-dominant .{prefix}__split {{ grid-template-columns:minmax(0,1.5fr) minmax(0,1fr); }}
.{prefix}__section--variant-copy-dominant .{prefix}__split {{ grid-template-columns:minmax(0,1fr) minmax(0,1.5fr); }}

.{prefix}__cards--grid {{ grid-template-columns:repeat(3,minmax(0,1fr)); }}
.{prefix}__cards--cols-2 {{ grid-template-columns:repeat(2,minmax(0,1fr)); }}
.{prefix}__cards--cols-3 {{ grid-template-columns:repeat(3,minmax(0,1fr)); }}
.{prefix}__cards--cols-4 {{ grid-template-columns:repeat(4,minmax(0,1fr)); }}
.{prefix}__cards--stack {{ display:flex; flex-direction:column; }}
.{prefix}__card {{ display:flex; flex-direction:column; min-width:0; overflow:hidden; border:1px solid var(--{prefix}-border); border-radius:{tokens["corner_radius_px"]}px; background:var(--{prefix}-surface); }}
.{prefix}__card-image {{ display:block; width:100%; height:auto; aspect-ratio:16/9; object-fit:cover; }}
.{prefix}__card-content {{ display:flex; flex:1; flex-direction:column; align-items:flex-start; padding:20px; }}
.{prefix}__card-eyebrow {{ margin:0 0 8px; color:var(--{prefix}-muted); font-size:.875em; }}
.{prefix}__card-content h3 {{ margin:0 0 10px; }}
.{prefix}__card-content p {{ margin:0 0 16px; }}
.{prefix}__card-link {{ margin-block-start:auto; color:var(--{prefix}-primary); font-weight:600; text-underline-offset:3px; }}
.{prefix}__stats {{ display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,160px),1fr)); gap:{tokens["grid_gap_px"]}px; margin:0; }}
.{prefix}__logo-cloud {{ display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,140px),1fr)); align-items:center; gap:{tokens["grid_gap_px"]}px; margin:0; padding:0; list-style:none; }}
.{prefix}__logo-cloud li {{ display:flex; min-width:0; min-height:100px; flex-direction:column; align-items:center; justify-content:center; gap:10px; padding:12px; text-align:center; }}
.{prefix}__logo-cloud img {{ display:block; width:auto; max-width:min(100%,180px); height:auto; max-height:64px; object-fit:contain; }}
.{prefix}__logo-cloud a {{ display:inline-flex; align-items:center; justify-content:center; min-height:44px; }}
.{prefix}__logo-cloud span {{ font-size:.9em; color:var(--{prefix}-muted); }}
.{prefix}__testimonials {{ display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr)); gap:{tokens["grid_gap_px"]}px; }}
.{prefix}__products {{ display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,280px),1fr)); gap:{tokens["grid_gap_px"]}px; }}
.{prefix}__product {{ display:grid; grid-template-columns:minmax(0,1fr); min-width:0; overflow:hidden; border:1px solid var(--{prefix}-border); border-radius:{tokens["corner_radius_px"]}px; }}
.{prefix}__product-image {{ display:block; width:100%; height:auto; aspect-ratio:4/3; object-fit:contain; background:var(--{prefix}-surface); }}
.{prefix}__product-content {{ display:flex; flex-direction:column; align-items:flex-start; gap:10px; padding:20px; }}
.{prefix}__product-content h3, .{prefix}__product-content p {{ margin:0; }}
.{prefix}__product-content ul {{ margin:0; padding-inline-start:1.25em; }}
.{prefix}__product-link {{ margin-block-start:auto; color:var(--{prefix}-primary); font-weight:600; text-underline-offset:3px; }}

.{prefix}__testimonial {{ display:flex; flex-direction:column; min-width:0; margin:0; padding:clamp(18px,3vw,28px); border:1px solid var(--{prefix}-border); border-radius:{tokens["corner_radius_px"]}px; }}
.{prefix}__testimonial blockquote {{ margin:0; }}
.{prefix}__testimonial blockquote p {{ margin:0; line-height:1.9; }}
.{prefix}__testimonial figcaption {{ display:flex; flex-direction:column; gap:3px; margin-block-start:18px; }}
.{prefix}__testimonial cite {{ font-style:normal; font-weight:700; }}
.{prefix}__testimonial figcaption span {{ color:var(--{prefix}-muted); font-size:.9em; }}

.{prefix}__stat {{ min-width:0; padding:20px; border:1px solid var(--{prefix}-border); border-radius:{tokens["corner_radius_px"]}px; }}
.{prefix}__stat dt {{ color:var(--{prefix}-muted); }}
.{prefix}__stat dd {{ display:flex; flex-direction:column; gap:4px; margin:8px 0 0; }}
.{prefix}__stat strong {{ color:var(--{prefix}-primary); font-size:clamp(1.5rem,3vw,2.5rem); line-height:1.2; }}
.{prefix}__stat span {{ color:var(--{prefix}-muted); font-size:.9em; }}
\n.{prefix}__button {{ display:inline-flex; align-items:center; justify-content:center; min-height:44px; padding:10px 18px; border:1px solid var(--{prefix}-primary); border-radius:{tokens["corner_radius_px"]}px; color:var(--{prefix}-on-primary); background:var(--{prefix}-primary); text-decoration:none; }}\n.{prefix}__media-showcase {{ display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); align-items:center; gap:clamp(24px,{tokens["grid_gap_px"]}px,64px); min-width:0; }}
.{prefix}__editorial-layout {{ display:grid; grid-template-columns:minmax(0,1.05fr) minmax(0,.95fr); grid-template-areas:"opening image" "blocks blocks"; gap:clamp(22px,{tokens["grid_gap_px"]}px,56px); align-items:start; min-width:0; }}
.{prefix}__editorial-opening {{ grid-area:opening; min-width:0; align-self:center; }}
.{prefix}__editorial-lead {{ max-width:22ch; margin:0 0 18px; font-size:clamp(1.45rem,3vw,2.5rem); font-weight:650; line-height:1.2; letter-spacing:-.025em; }}
.{prefix}__editorial-intro {{ max-width:64ch; margin:0; color:var(--{prefix}-muted); font-size:1.05em; line-height:{tokens["line_height"]}; }}
.{prefix}__editorial-image {{ grid-area:image; min-width:0; margin:0; overflow:hidden; border-radius:{tokens["corner_radius_px"]}px; background:var(--{prefix}-surface); }}
.{prefix}__editorial-image img {{ display:block; width:100%; height:100%; min-height:300px; max-height:620px; aspect-ratio:4/5; object-fit:cover; }}
.{prefix}__editorial-image--contain img {{ object-fit:contain; padding:clamp(10px,2vw,28px); }}
.{prefix}__editorial-secondary {{ grid-area:secondary; min-width:0; margin:0; overflow:hidden; border-radius:{tokens["corner_radius_px"]}px; }}
.{prefix}__editorial-secondary img {{ display:block; width:100%; height:100%; max-height:420px; aspect-ratio:5/4; object-fit:cover; }}
.{prefix}__editorial-blocks {{ grid-area:blocks; display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:clamp(20px,{tokens["grid_gap_px"]}px,44px); min-width:0; }}
.{prefix}__editorial-block {{ display:grid; grid-template-columns:auto minmax(0,1fr); align-content:start; gap:14px; min-width:0; padding-block-start:18px; border-block-start:1px solid var(--{prefix}-border); }}
.{prefix}__editorial-index {{ color:var(--{prefix}-primary); font-size:.82em; font-variant-numeric:tabular-nums; font-weight:700; letter-spacing:.08em; }}
.{prefix}__editorial-block h3 {{ margin:0 0 9px; font-size:clamp(1.05rem,1.6vw,1.35rem); }}
.{prefix}__editorial-block p {{ margin:0; line-height:{tokens["line_height"]}; }}
.{prefix}__editorial-block-media {{ grid-column:2; margin:8px 0 0; overflow:hidden; border-radius:max(0px,{tokens["corner_radius_px"]-2}px); }}
.{prefix}__editorial-block-media img {{ display:block; width:100%; height:auto; max-height:320px; object-fit:cover; }}
.{prefix}__editorial-layout--asymmetric .{prefix}__editorial-block:nth-child(odd) {{ transform:translateY(8px); }}
.{prefix}__editorial-layout--diptych {{ grid-template-columns:minmax(0,1fr) minmax(0,1fr); grid-template-areas:"opening opening" "image secondary" "blocks blocks"; }}
.{prefix}__editorial-layout--diptych .{prefix}__editorial-image img, .{prefix}__editorial-layout--diptych .{prefix}__editorial-secondary img {{ aspect-ratio:5/4; min-height:220px; }}
.{prefix}__editorial-layout--essay {{ grid-template-columns:minmax(0,1fr); grid-template-areas:"opening" "image" "blocks"; }}
.{prefix}__editorial-layout--essay .{prefix}__editorial-opening {{ max-width:78ch; }}
.{prefix}__editorial-layout--essay .{prefix}__editorial-image img {{ aspect-ratio:16/7; min-height:220px; max-height:520px; }}
.{prefix}__editorial-layout--essay .{prefix}__editorial-blocks {{ grid-template-columns:repeat(2,minmax(0,1fr)); }}
@media (max-width:760px) {{
  .{prefix}__editorial-layout, .{prefix}__editorial-layout--diptych, .{prefix}__editorial-layout--essay {{ grid-template-columns:minmax(0,1fr); grid-template-areas:"opening" "image" "secondary" "blocks"; gap:20px; }}
  .{prefix}__editorial-image img, .{prefix}__editorial-layout--diptych .{prefix}__editorial-image img, .{prefix}__editorial-layout--diptych .{prefix}__editorial-secondary img {{ min-height:0; max-height:none; aspect-ratio:4/3; }}
  .{prefix}__editorial-blocks, .{prefix}__editorial-layout--essay .{prefix}__editorial-blocks {{ grid-template-columns:minmax(0,1fr); gap:18px; }}
}}
.{prefix}__factory-intro {{ max-width:76ch; margin:0 0 22px; line-height:{tokens["line_height"]}; }}
.{prefix}__factory-hero-media {{ margin:0 0 30px; overflow:hidden; border-radius:{tokens["corner_radius_px"]}px; background:var(--{prefix}-surface); }}
.{prefix}__factory-hero-media img {{ display:block; width:100%; max-height:560px; aspect-ratio:16/7; object-fit:cover; }}
.{prefix}__factory-hero-media--contain img {{ object-fit:contain; padding:clamp(10px,2vw,28px); }}
.{prefix}__factory-chapters {{ display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:22px; margin:0; padding:0; list-style:none; counter-reset:factory-chapter; }}
.{prefix}__factory-chapter {{ position:relative; min-width:0; padding:22px; border:1px solid var(--{prefix}-border); border-radius:{tokens["corner_radius_px"]}px; background:var(--{prefix}-surface); counter-increment:factory-chapter; }}
.{prefix}__factory-chapter h3 {{ margin:0 0 10px; }}
.{prefix}__factory-chapter > p:not(.{prefix}__factory-date) {{ margin:0; line-height:{tokens["line_height"]}; }}
.{prefix}__factory-date {{ margin:0 0 8px; color:var(--{prefix}-muted); font-size:.9em; }}
.{prefix}__factory-chapter-media {{ margin:18px 0 0; overflow:hidden; border-radius:max(0px,{tokens["corner_radius_px"]-2}px); }}
.{prefix}__factory-chapter-media img {{ display:block; width:100%; height:auto; max-height:300px; object-fit:cover; }}
.{prefix}__factory-chapters--timeline {{ grid-template-columns:1fr; gap:0; padding-inline-start:22px; border-inline-start:2px solid var(--{prefix}-border); }}
.{prefix}__factory-chapters--timeline .{prefix}__factory-chapter {{ margin-block-end:18px; }}
.{prefix}__factory-chapters--timeline .{prefix}__factory-chapter::before {{ content:""; position:absolute; inset-block-start:26px; inset-inline-start:-31px; width:14px; height:14px; border-radius:50%; background:var(--{prefix}-primary); border:3px solid var(--{prefix}-surface); }}
.{prefix}__factory-chapters--process {{ grid-template-columns:repeat(3,minmax(0,1fr)); }}
@media (max-width:760px) {{ .{prefix}__factory-hero-media img {{ aspect-ratio:4/3; max-height:none; }} .{prefix}__factory-chapters, .{prefix}__factory-chapters--process {{ grid-template-columns:minmax(0,1fr); }} }}
.{prefix}__technical-intro {{ max-width:72ch; line-height:{tokens["line_height"]}; }}
.{prefix}__technical-grid {{ display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr)); gap:12px; margin:24px 0 0; }}
.{prefix}__technical-item {{ min-width:0; padding:16px; border:1px solid var(--{prefix}-border); border-radius:{tokens["corner_radius_px"]}px; background:var(--{prefix}-surface); }}
.{prefix}__technical-item dt {{ color:var(--{prefix}-muted); font-size:.92em; margin-block-end:8px; }}
.{prefix}__technical-item dd {{ margin:0; font-weight:700; overflow-wrap:anywhere; }}
.{prefix}__technical-item small {{ display:block; margin-block-start:6px; color:var(--{prefix}-muted); font-weight:400; line-height:1.5; }}
.{prefix}__technical-table-wrap {{ max-width:100%; overflow-x:auto; margin-block-start:20px; }}
.{prefix}__technical-table {{ width:100%; border-collapse:collapse; text-align:start; }}
.{prefix}__technical-table th, .{prefix}__technical-table td {{ padding:13px 16px; border-block-end:1px solid var(--{prefix}-border); text-align:start; vertical-align:top; }}
.{prefix}__technical-table th {{ width:34%; font-weight:600; color:var(--{prefix}-muted); }}
.{prefix}__technical-table td strong {{ font-weight:700; }}
.{prefix}__technical-table td small {{ display:block; margin-block-start:5px; color:var(--{prefix}-muted); }}
.{prefix}__technical-split {{ display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); gap:{tokens["grid_gap_px"]}px; align-items:center; }}
.{prefix}__technical-media {{ min-width:0; margin:0; overflow:hidden; border-radius:{tokens["corner_radius_px"]}px; }}
.{prefix}__technical-media img {{ display:block; width:100%; max-height:560px; min-height:240px; object-fit:cover; }}
.{prefix}__technical-media--contain {{ background:var(--{prefix}-surface); }}
.{prefix}__technical-media--contain img {{ object-fit:contain; padding:clamp(8px,2vw,24px); }}
@media (max-width:760px) {{ .{prefix}__technical-split {{ grid-template-columns:minmax(0,1fr); gap:18px; }} .{prefix}__technical-media img {{ min-height:0; max-height:none; aspect-ratio:4/3; }} }}
.{prefix}__media-showcase-media {{ min-width:0; margin:0; overflow:hidden; border-radius:{tokens["corner_radius_px"]}px; }}
.{prefix}__media-showcase-media img {{ display:block; width:100%; height:100%; max-height:620px; min-height:280px; object-fit:cover; }}
.{prefix}__media-showcase-media--contain {{ background:var(--{prefix}-surface); }}
.{prefix}__media-showcase-media--contain img {{ object-fit:contain; padding:clamp(8px,2vw,24px); }}
.{prefix}__media-showcase-copy {{ min-width:0; }}
.{prefix}__media-showcase-copy h2 {{ margin-block:0 14px; }}
.{prefix}__media-showcase-copy > p:not(.{prefix}__eyebrow) {{ line-height:{tokens["line_height"]}; }}
.{prefix}__media-showcase-highlights {{ display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:14px; margin:24px 0; padding:0; list-style:none; }}
.{prefix}__media-showcase-highlights li {{ display:flex; flex-direction:column; gap:5px; min-width:0; padding-block-start:12px; border-block-start:2px solid var(--{prefix}-border); }}
.{prefix}__media-showcase-highlights strong {{ font-weight:700; }}
.{prefix}__media-showcase-highlights span {{ color:var(--{prefix}-muted); line-height:1.65; }}
.{prefix}__section--variant-image-dominant .{prefix}__media-showcase {{ grid-template-columns:minmax(0,1.4fr) minmax(0,1fr); }}
.{prefix}__section--variant-overlap .{prefix}__media-showcase {{ grid-template-columns:minmax(0,1.1fr) minmax(0,1fr); gap:0; }}
.{prefix}__section--variant-overlap .{prefix}__media-showcase-copy {{ position:relative; z-index:1; margin-inline-start:-48px; padding:clamp(20px,3vw,40px); background:var(--{prefix}-surface); border:1px solid var(--{prefix}-border); border-radius:{tokens["corner_radius_px"]}px; }}
.{prefix}__section--variant-overlap .{prefix}__media-showcase--image-end .{prefix}__media-showcase-copy {{ margin-inline-start:0; margin-inline-end:-48px; }}
.{prefix}__section--variant-stacked .{prefix}__media-showcase {{ grid-template-columns:1fr; }}
.{prefix}__section--variant-stacked .{prefix}__media-showcase-media img {{ max-height:480px; }}
.{prefix}__media-showcase--image-end .{prefix}__media-showcase-media {{ grid-column:2; grid-row:1; }}
.{prefix}__media-showcase--image-end .{prefix}__media-showcase-copy {{ grid-column:1; grid-row:1; }}
@media (max-width:760px) {{
  .{prefix}__media-showcase, .{prefix}__section--variant-image-dominant .{prefix}__media-showcase, .{prefix}__section--variant-overlap .{prefix}__media-showcase {{ grid-template-columns:minmax(0,1fr); gap:20px; }}
  .{prefix}__media-showcase--image-end .{prefix}__media-showcase-media, .{prefix}__media-showcase--image-end .{prefix}__media-showcase-copy {{ grid-column:auto; grid-row:auto; }}
  .{prefix}__section--variant-overlap .{prefix}__media-showcase-copy, .{prefix}__section--variant-overlap .{prefix}__media-showcase--image-end .{prefix}__media-showcase-copy {{ margin:0; }}
  .{prefix}__media-showcase-media img {{ min-height:0; max-height:none; aspect-ratio:4/3; }}
}}
.{prefix}__split {{ display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); align-items:center; gap:{tokens["grid_gap_px"]}px; }}\n.{prefix}__split img {{ display:block; width:100%; height:auto; }}\n.{prefix}__split-image--left img {{ grid-column:1; grid-row:1; }}\n.{prefix}__steps {{ display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:{tokens["grid_gap_px"]}px; padding-inline-start:1.5em; }}\n.{prefix}__step {{ padding:16px; border:1px solid currentColor; border-radius:{tokens["corner_radius_px"]}px; }}\n.{prefix}__accordion-item {{ border-block-end:1px solid var(--{prefix}-border); padding-block:14px; }}\n.{prefix}__accordion-item summary {{ cursor:pointer; font-weight:600; }}\n.{prefix}__accordion-body {{ line-height:1.8; }}\n@media (max-width:760px) {{ .{prefix}__split, .{prefix}__steps {{ grid-template-columns:1fr; }} .{prefix}__split-image--left img, .{prefix}__split-image--left .{prefix}__split-copy {{ grid-column:auto; grid-row:auto; }} }}\n.{prefix}__gallery {{ display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr)); gap:{tokens["grid_gap_px"]}px; }}\n.{prefix}__gallery-item {{ min-width:0; margin:0; }}\n.{prefix}__gallery-item img {{ display:block; width:100%; height:auto; }}\n.{prefix}__gallery-item figcaption {{ margin-block-start:8px; line-height:1.6; }}\n.{prefix}__group {{ min-width:0; }}
.{prefix}__group--grid {{ display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:{tokens["grid_gap_px"]}px; }}
.{prefix}__group--stack {{ display:flex; flex-direction:column; gap:{tokens["grid_gap_px"]}px; }}
.{prefix}__group--cols-1 {{ grid-template-columns:1fr; }}
.{prefix}__group--cols-2 {{ grid-template-columns:repeat(2,minmax(0,1fr)); }}
.{prefix}__group--cols-3 {{ grid-template-columns:repeat(3,minmax(0,1fr)); }}
.{prefix}__group--cols-4 {{ grid-template-columns:repeat(4,minmax(0,1fr)); }}
.{prefix}__group > .{prefix}__section {{ min-width:0; margin-block:0; }}
@media (max-width:760px) {{ .{prefix}__group--grid {{ grid-template-columns:1fr; }} }}
.{prefix}__tabs {{ min-width:0; }}
.{prefix}__tab-list {{ display:flex; flex-wrap:wrap; gap:8px; border-block-end:1px solid currentColor; }}
.{prefix}__tab {{ min-height:44px; padding:10px 16px; border:1px solid transparent; border-block-end:3px solid transparent; background:transparent; color:inherit; font:inherit; cursor:pointer; }}
.{prefix}__tab[aria-selected="true"] {{ border-color:currentColor; font-weight:700; }}
.{prefix}__tab:focus-visible, .{prefix}__tab-panel:focus-visible {{ outline:2px solid currentColor; outline-offset:3px; }}
.{prefix}__tab-panel {{ padding-block:18px; line-height:1.8; }}
.{prefix}__table-wrap {{ max-width:100%; overflow-x:auto; }}\n.{prefix}__comparison {{ width:100%; border-collapse:collapse; text-align:start; }}\n.{prefix}__comparison th, .{prefix}__comparison td {{ padding:12px 14px; border:1px solid var(--{prefix}-border); text-align:start; vertical-align:top; }}\n.{prefix}__comparison thead th {{ font-weight:700; }}\n.{prefix} figure {{ margin:0; }}\n.{prefix} figure img {{ display:block; max-width:100%; height:auto; }}\n@media (max-width:760px) {{ .{prefix}__grid, .{prefix}__cards--grid {{ grid-template-columns:1fr; }}
  .{prefix}__section--variant-split {{ grid-template-columns:1fr; }}
  .{prefix}__section--variant-horizontal .{prefix}__product {{ grid-template-columns:1fr; }}
  .{prefix}__section--variant-horizontal .{prefix}__product-image {{ min-height:0; aspect-ratio:4/3; }}
  .{prefix}__section--variant-editorial .{prefix}__card + .{prefix}__card {{ border-inline-start:0; border-block-start:1px solid var(--{prefix}-border); }}
 }}\n"""
    if spec["dir"]=="rtl":
        css+=f".{prefix} {{ direction:rtl; }}\n"
    def appearance_rules(items, parent_index=""):
        rules=[]
        for item_index,item in enumerate(items,1):
            item_path=f"{parent_index}-{item_index}" if parent_index else str(item_index)
            appearance=item.get("appearance")
            if appearance:
                declarations=[]
                mapping={"background":"background-color","color":"color","border_color":"border-color",
                         "padding_block_px":"padding-block","padding_inline_px":"padding-inline",
                         "content_width_px":"max-width","text_align":"text-align",
                         "radius_px":"border-radius","border_width_px":"border-width"}
                for key,value in appearance.items():
                    css_value=f"{value}px" if key.endswith("_px") else value
                    declarations.append(f"{mapping[key]}:{css_value}")
                if "border_color" in appearance or "border_width_px" in appearance:
                    declarations.append("border-style:solid")
                if "border_color" in appearance and "border_width_px" not in appearance:
                    declarations.append("border-width:1px")
                if "content_width_px" in appearance:
                    declarations.append("margin-inline:auto")
                suffix=item_path.replace("-","-")
                rules.append(f".{prefix}__section--appearance-{suffix} {{ {';'.join(declarations)}; }}")
            if item.get("type")=="group":
                rules.extend(appearance_rules(item.get("children",[]),item_path))
        return rules
    css += "\n".join(appearance_rules(spec["sections"])) + "\n"
    for group_index,section in enumerate(spec["sections"],1):
        if section.get("type")!="group":
            continue
        weights=section.get("column_weights")
        if weights:
            tracks=" ".join(f"minmax(0,{weight}fr)" for weight in weights)
            css += f".{prefix}__group--weights-{group_index} {{ grid-template-columns:{tracks}; }}\n"
        for child_index,child in enumerate(section.get("children",[]),1):
            child_selector=f"#{prefix}-section-{group_index}-{child_index}"
            column_span=child.get("column_span",1)
            row_span=child.get("row_span",1)
            if column_span>1:
                css += f"{child_selector} {{ grid-column:span {column_span}; }}\n"
            if row_span>1:
                css += f"{child_selector} {{ grid-row:span {row_span}; }}\n"
            if column_span>1 or row_span>1:
                css += f"@media (max-width:760px) {{ {child_selector} {{ grid-column:auto; grid-row:auto; }} }}\n"
            if child.get("mobile_order") is not None:
                css += f"@media (max-width:760px) {{ {child_selector} {{ order:{child['mobile_order']}; }} }}\n"
    js_text=""
    if any(section["type"]=="tabs" for section in spec["sections"]):
        js_path=out/"page-new.js"
        if not js_path.is_file(): raise SystemExit("Page JS file missing; run add-page first.")
        existing_js=js_path.read_text(encoding="utf-8")
        js_start,js_end=("// "+page_name,"// END "+page_name)
        if existing_js.count(js_start)!=1 or existing_js.count(js_end)!=1:
            raise SystemExit("Expected exactly one page JS block; run add-page and do not edit its block first.")
        js_a=existing_js.index(js_start)+len(js_start); js_b=existing_js.index(js_end)
        if existing_js[js_a:js_b].strip(): raise SystemExit("Page JS block is not empty; refusing to overwrite.")
        js_code="""
document.querySelectorAll('[data-tabs]').forEach((root) => {
  if (!root.dataset.tabs.startsWith("__PAGE_PREFIX__-tabs-")) return;
  const tabs = Array.from(root.querySelectorAll('[role="tab"]'));
  const panels = Array.from(root.querySelectorAll('[role="tabpanel"]'));
  if (!tabs.length || tabs.length !== panels.length) return;
  const activate = (nextIndex, moveFocus = true) => {
    tabs.forEach((tab, index) => {
      const active = index === nextIndex;
      tab.setAttribute("aria-selected", String(active));
      tab.tabIndex = active ? 0 : -1;
      panels[index].hidden = !active;
    });
    if (moveFocus) tabs[nextIndex].focus();
  };
  tabs.forEach((tab, index) => {
    tab.addEventListener("click", () => activate(index, false));
    tab.addEventListener("keydown", (event) => {
      let next = index;
      if (event.key === "ArrowRight" || event.key === "ArrowDown") next = (index + 1) % tabs.length;
      else if (event.key === "ArrowLeft" || event.key === "ArrowUp") next = (index - 1 + tabs.length) % tabs.length;
      else if (event.key === "Home") next = 0;
      else if (event.key === "End") next = tabs.length - 1;
      else return;
      event.preventDefault();
      activate(next);
    });
  });
});
"""
        js_code=js_code.replace("__PAGE_PREFIX__",prefix)
        js_text=existing_js[:js_a]+"\n"+js_code+existing_js[js_b:]
    html_text="\n".join(meta)
    from html_output_audit import audit_generated_html
    audit = audit_generated_html(html_text, css, js_text, spec, page_name)
    audit_path = pages / (stem + ".build-audit.json")
    if audit["status"] != "passed":
        raise SystemExit("Post-build HTML audit blocked output: " + "; ".join(audit["errors"]))
    css_path=out/"page-new.css"; css_text=css_path.read_text(encoding="utf-8") if css_path.exists() else ""
    start,end=("/* "+page_name+" */","/* END "+page_name+" */")
    if css_text.count(start)!=1 or css_text.count(end)!=1: raise SystemExit("Expected exactly one empty page CSS block; run add-page and do not edit its block first.")
    a=css_text.index(start)+len(start); b=css_text.index(end)
    if css_text[a:b].strip(): raise SystemExit("Page CSS block is not empty; refusing to overwrite.")
    css_path.write_text(css_text[:a]+"\n"+css+css_text[b:],encoding="utf-8")
    if js_text: js_path.write_text(js_text,encoding="utf-8")
    page.write_text(html_text,encoding="utf-8")
    ledger={"schema_version":1,"page":page_name,"generated_at":datetime.now(timezone.utc).isoformat(),
      "claims":spec["claims"],"approval":{"claims_verified":bool(authorization),"content_approved":bool(authorization),
      "visual_approved":bool(authorization),"html_generation_reviewed":bool(authorization),
      "human_authorization":authorization},
      "limitations":["HTML is deterministically compiled from this structured specification; no AI model is called.",
      "Claim sources are path-checked but claim meaning and exact support still require human verification.",
      "CSS is a conservative starter layer and must be reviewed against the actual shared design system.",
      "CMS asset loading/integration is not automatic.",
      "Build authorization is hash-bound to the page specification and quality report; later changes invalidate the approval."]}
    ledger_path=pages/(stem+".claim-ledger.json")
    ledger_path.write_text(json.dumps(ledger,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    audit_path.write_text(json.dumps(audit,ensure_ascii=False,indent=2)+"\n",encoding="utf-8")
    return {"html":str(page),"css":str(css_path),"claim_ledger":str(ledger_path),"build_audit":str(audit_path),"audit_status":audit["status"],"sections":len(spec["sections"]),"claims":len(spec["claims"]),"approval":ledger["approval"],
      "human_authorization_required":True,"human_authorization_verified":bool(authorization)}
