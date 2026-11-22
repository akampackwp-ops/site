#!/usr/bin/env python3
"""Conservative CSS token and selector-consumer audit for AkamPack shared styles."""
from __future__ import annotations

import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
CSS_FILES = (ROOT / "theme/css/mother.css", ROOT / "theme/css/rtl.css")
JS_FILES = tuple((ROOT / "theme/js").glob("*.js"))
FONT_SCAN_FILES = tuple(path for path in (ROOT / "theme").rglob("*") if path.is_file() and path.suffix.lower() in {".html", ".css", ".js", ".py"} and path.name != "audit_css_consumers.py")
HTML_FILES = tuple((ROOT / "theme").glob("*.html"))


def main() -> int:
    css = "\n".join(path.read_text(encoding="utf-8") for path in CSS_FILES)
    forbidden_font_pattern = re.compile(r"Yekan(?:\s*Bakh|Bakh)?|Estedad|Vazirmatn|IRANSans(?:X)?", re.I)
    removed_font_references = {
        str(path.relative_to(ROOT)): sorted(set(forbidden_font_pattern.findall(path.read_text(encoding="utf-8"))))
        for path in FONT_SCAN_FILES
        if forbidden_font_pattern.search(path.read_text(encoding="utf-8"))
    }
    no_removed_font_references = not removed_font_references
    duplicate_dana_stack_pattern = re.compile(r"""(?:(?:"Dana"|'Dana'|Dana)\s*,\s*){2,}""", re.I)
    duplicate_dana_font_stacks = {
        str(path.relative_to(ROOT)): [
            source_line.strip()
            for source_line in path.read_text(encoding="utf-8").splitlines()
            if duplicate_dana_stack_pattern.search(source_line)
        ]
        for path in FONT_SCAN_FILES
        if any(duplicate_dana_stack_pattern.search(source_line) for source_line in path.read_text(encoding="utf-8").splitlines())
    }
    no_duplicate_dana_font_stacks = not duplicate_dana_font_stacks
    html_sources = [path.read_text(encoding="utf-8") for path in HTML_FILES]
    js_sources = [path.read_text(encoding="utf-8") for path in JS_FILES]
    consumers = "\n".join((*html_sources, *js_sources))
    rtl_css = (ROOT / "theme/css/rtl.css").read_text(encoding="utf-8")
    css_sources = {path: path.read_text(encoding="utf-8") for path in CSS_FILES}
    css_without_comments_all = {
        path: re.sub(r"/\*.*?\*/", lambda match: "\n" * match.group(0).count("\n"), source, flags=re.S)
        for path, source in css_sources.items()
    }
    commented_out_declarations = {
        str(path.relative_to(ROOT)): [
            match.group(1).strip()
            for match in re.finditer(r"/\*([\s\S]*?)\*/", source)
            if re.search(r"(?m)^\s*(?:[-a-z]+)\s*:", match.group(1), re.I)
        ]
        for path, source in css_sources.items()
    }
    commented_out_declarations = {
        path: declarations for path, declarations in commented_out_declarations.items() if declarations
    }
    empty_css_rules = {
        str(path.relative_to(ROOT)): [
            source.count("\n", 0, match.start()) + 1
            for match in re.finditer(r"(?:^|})\s*[^{}@]+\{\s*\}", source)
        ]
        for path, source in css_without_comments_all.items()
    }
    empty_css_rules = {path: lines for path, lines in empty_css_rules.items() if lines}
    trailing_css_whitespace = {
        str(path.relative_to(ROOT)): [
            index for index, line in enumerate(source.splitlines(), 1) if line.rstrip() != line
        ]
        for path, source in css_sources.items()
    }
    trailing_css_whitespace = {
        path: lines for path, lines in trailing_css_whitespace.items() if lines
    }
    clean_css_source = not commented_out_declarations and not empty_css_rules and not trailing_css_whitespace
    # @font-face is intentionally hosted by rtl.css because these files are
    # Persian/Arabic faces. Strip those blocks before checking layout rules.
    rtl_without_font_faces = re.sub(r"@font-face\s*\{[^{}]*\}", "", rtl_css)
    rtl_without_font_faces = re.sub(r"/\*.*?\*/", "", rtl_without_font_faces, flags=re.S)
    font_face_count = len(re.findall(r"@font-face\s*\{", rtl_css))
    font_face_blocks = re.findall(r"@font-face\s*\{([^{}]*)\}", rtl_css)
    font_face_keys = [
        (
            re.search(r"font-family\s*:\s*([^;]+);", block, re.I).group(1).strip().strip('"').strip("'")
            if re.search(r"font-family\s*:\s*([^;]+);", block, re.I) else "",
            re.search(r"font-weight\s*:\s*([^;]+);", block, re.I).group(1).strip()
            if re.search(r"font-weight\s*:\s*([^;]+);", block, re.I) else "",
        )
        for block in font_face_blocks
    ]
    invalid_font_faces = [
        index + 1 for index, block in enumerate(font_face_blocks)
        if not re.search(r"font-display\s*:\s*swap\s*;", block, re.I)
    ]
    duplicate_font_faces = sorted({
        key for key in font_face_keys if key != ("", "") and font_face_keys.count(key) > 1
    })
    only_dana_font_faces = bool(font_face_keys) and all(family.lower() == "dana" for family, _ in font_face_keys)
    rtl_allowed_properties = {"direction", "text-align", "padding-inline-start", "padding-inline-end", "unicode-bidi"}
    rtl_layout_properties = sorted(set(re.findall(
        r"(?im)^\s*([a-z-]+)\s*:", rtl_without_font_faces
    )))
    unexpected_rtl_properties = sorted(set(rtl_layout_properties) - rtl_allowed_properties)
    rtl_selectors = [selector.strip() for selector in re.findall(r"([^{}]+)\{", rtl_without_font_faces)
                     if selector.strip() and not selector.strip().startswith("@")]
    unscoped_rtl_selectors = [selector for selector in rtl_selectors
                              if not re.search(r'html\s*\[dir\s*=\s*["\']rtl["\']\s*\]', selector, re.I)]
    rtl_font_files = [value.strip().strip("\'\\\"") for value in re.findall(r"url\(\s*([^)]+)\s*\)", rtl_css)]
    missing_rtl_font_files = [value for value in rtl_font_files
                              if not (ROOT / "theme/css" / value).resolve().is_file()]
    new_page_direction_mismatches = []
    theme_color_mismatches = []
    body_base_match = re.search(r"(?m)^body\s*\{([^{}]*)\}", css)
    body_background_match = re.search(r"background\s*:\s*(#[0-9a-fA-F]{3,8})\s*;", body_base_match.group(1), re.I) if body_base_match else None
    expected_theme_color = body_background_match.group(1).lower() if body_background_match else None
    for page_name in ("1-new.html", "2-new.html", "3-new.html", "50.html"):
        page_path = ROOT / "theme" / page_name
        if not page_path.is_file():
            continue
        page = page_path.read_text(encoding="utf-8")
        root_tag = re.search(r"<html\b[^>]*>", page, re.I)
        direction = re.search(r'dir="([^"]+)"', root_tag.group(0), re.I) if root_tag else None
        has_rtl_link = bool(re.search(r'href="[^"]*css/rtl\.css"', page, re.I))
        if not direction or (direction.group(1).lower() == "rtl") != has_rtl_link:
            new_page_direction_mismatches.append(page_name)
        theme_color = re.search(r'<meta\s+name="theme-color"\s+content="([^"]+)"', page, re.I)
        if not expected_theme_color or not theme_color or theme_color.group(1).strip().lower() != expected_theme_color.lower():
            theme_color_mismatches.append(page_name)
    forbidden_rtl_properties = sorted(set(re.findall(
        r"(?im)^\s*(font-family|font-size|font-weight|font-style|font-feature-settings|line-height|letter-spacing|height|min-height|max-height|width|min-width|max-width|block-size|min-block-size|max-block-size|inline-size|min-inline-size|max-inline-size)\s*:",
        rtl_without_font_faces,
    )))
    physical_rtl_declarations = [
        f"{match.group(1).strip()}: {match.group(2).strip()}"
        for match in re.finditer(
            r"(?im)^\s*((?:margin|padding|border)(?:-(?:left|right)(?:-[a-z-]+)?)?|inset(?:-(?:left|right))?|left|right)\s*:\s*([^;]+);",
            rtl_without_font_faces,
        )
    ]
    rtl_safe_area_logical_valid = bool(
        re.search(r"padding-inline-start\s*:\s*max\(\s*0px\s*,\s*env\(safe-area-inset-right\)\s*\)", rtl_without_font_faces, re.I)
        and re.search(r"padding-inline-end\s*:\s*max\(\s*0px\s*,\s*env\(safe-area-inset-left\)\s*\)", rtl_without_font_faces, re.I)
    )
    rtl_has_motion_query = "prefers-reduced-motion" in rtl_css
    skiplink_block = re.search(r"\.skiplink\s*\{([^{}]*)\}", css, re.S)
    reduced_motion_block = re.search(
        r"@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{([^{}]*(?:\{[^{}]*\}[^{}]*)*)\}",
        css,
        re.S,
    )
    map_pin_block = re.search(r"\.mappin\s*\{([^{}]*)\}", css, re.S)
    map_pin_fallback_valid = bool(
        map_pin_block
        and re.search(r"left\s*:\s*50%", map_pin_block.group(1))
        and re.search(r"top\s*:\s*50%", map_pin_block.group(1))
    )
    map_countries = ("turkey", "iraq", "georgia", "armenia", "turkmenistan", "afghanistan", "russia")
    map_country_positions_valid = all(
        re.search(r'\.mappin\[data-country=["\']' + re.escape(country) + r'["\']\]\s*\{[^{}]*left\s*:\s*\d+%[^{}]*top\s*:\s*\d+%', css)
        for country in map_countries
    )
    skiplink_motion_accessible = bool(
        skiplink_block
        and re.search(r"transition\s*:\s*[^;]*inset-block-start", skiplink_block.group(1))
        and reduced_motion_block
        and re.search(r"transition-duration\s*:\s*\.01ms\s*!important", reduced_motion_block.group(1))
    )
    forced_rtl_layout = re.findall(
        r"(?is)([^{}]+)\{[^{}]*direction\s*:\s*rtl\s*;[^{}]*\}", css
    )
    forced_rtl_layout = [selector.strip() for selector in forced_rtl_layout
        if not re.search(r"html\s*\[dir\s*=\s*['\"]?rtl", selector, re.I)]
    global_motion_selectors = []
    for match in re.finditer(r"([^{}]+)\{([^{}]*)\}", css):
        selector_group, rule_body = match.groups()
        if not re.search(r"\b(?:animation|transform|opacity)\s*:", rule_body, re.I):
            continue
        for selector in selector_group.split(","):
            selector = selector.strip()
            if re.match(r"^(?:html|body)(?:\b|[.#:[>+~ ])", selector, re.I):
                global_motion_selectors.append(selector)
    component_scope_violations = [line.strip() for line in css.splitlines()
        if line.strip().startswith(".theme ") or line.strip().startswith("main ")]
    white_body_default = bool(re.search(r"(?m)^body\s*\{[^{}]*background:\s*#(?:fff|ffffff)\s*;", css, re.I))
    bounded_panel_classes = all(f".box-{name}" in css for name in ("soft", "brand", "accent", "dark"))
    radius_values = [match.group(1).strip() for match in re.finditer(r"border-radius\s*:\s*([^;]+);", css)]
    no_component_zero_radius = not re.search(r"border-radius\s*:\s*0(?:px)?\s*;", css)
    radius5_rule_valid = bool(re.search(
        r"body\.radius5\s+:where\(\*\)\s*\{[^{}]*border-radius\s*:\s*5px\s*;",
        css, re.S
    ))
    map_marker_radius_valid = bool(
        re.search(r"\.mappindot\s*\{[^{}]*border-radius\s*:\s*50%\s*;", css, re.S)
        and re.search(r"\.mappindot::after\s*\{[^{}]*border-radius\s*:\s*50%\s*;", css, re.S)
    )
    radius_values_valid = all(value in {"5px", "50%"} for value in radius_values)
    button_base = re.search(r"(?ms)^\.button\s*\{([^{}]*)\}", css)
    button_base_rules = button_base.group(1) if button_base else ""
    button_base_font_size_12 = bool(re.search(r"(?m)^\s*font-size\s*:\s*12px\s*;", button_base_rules))
    button_base_weight_600 = bool(re.search(r"(?m)^\s*font-weight\s*:\s*600\s*;", button_base_rules))
    button_base_borderless = bool(re.search(r"(?m)^\s*border\s*:\s*0\s*;", button_base_rules))
    outline_button_has_border = bool(re.search(r"(?ms)^\.button\.outline\s*\{[^{}]*border\s*:\s*1px solid", css))
    light_button_does_not_control_border = bool(re.search(r"(?ms)^\.button\.light\s*\{([^{}]*)\}", css)) and not re.search(r"(?ms)^\.button\.light\s*\{[^{}]*border\s*:", css)
    greenlight_button_uses_green_fill = bool(re.search(r"(?ms)^\.button\.greenlight\s*\{[^{}]*background\s*:\s*#d3e7a2", css))
    light_button_uses_neutral_fill = bool(re.search(r"(?ms)^\.button\.light\s*\{[^{}]*background\s*:\s*#f2f5f7", css))
    outline_hover_stays_transparent = bool(re.search(r"(?ms)^\.button\.outline:hover[^{}]*\{[^{}]*background\s*:\s*transparent", css))
    nav_hover_has_no_underline = bool(re.search(r"(?ms)^\.header \.nav a:hover\s*\{([^{}]*)\}", css)) and not re.search(r"(?ms)^\.header \.nav a:hover\s*\{[^{}]*text-decoration\s*:\s*underline", css)
    button_variant_rules = [
        match.group(1) for match in re.finditer(
            r"(?ms)^\.(?:button\.(?:outline|light|greenlight|blue)|outlinebutton|secondary|textbutton)\s*\{([^{}]*)\}",
            css
        )
    ]
    button_variants_keep_shared_dimensions = bool(button_variant_rules) and all(
        not re.search(r"(?m)^\s*(?:min-height|padding(?:-inline|-block)?)\s*:", rules)
        for rules in button_variant_rules
    )
    button_variants_keep_shared_typography = bool(button_variant_rules) and all(
        not re.search(r"(?m)^\s*(?:font-size|font-weight)\s*:", rules)
        for rules in button_variant_rules
    )
    button_variants_only_color_border_background = bool(button_variant_rules) and all(
        set(re.findall(r"(?m)^\s*([a-z-]+)\s*:", rules, re.I))
        <= {"border", "border-color", "border-width", "border-style", "background", "color"}
        for rules in button_variant_rules
    )
    css_without_comments = re.sub(r"/\*.*?\*/", lambda match: "\n" * match.group(0).count("\n"), css, flags=re.S)
    root_token_blocks = re.findall(r":root\s*\{[^{}]*\}", css_without_comments, re.S)
    custom_property_declarations = re.findall(r"(?m)^\s*--[a-zA-Z0-9_-]+\s*:", css_without_comments)
    variable_references = re.findall(r"\bvar\s*\(", css_without_comments)
    no_centralized_design_tokens = not root_token_blocks and not custom_property_declarations and not variable_references
    literal_color_values = re.findall(r"#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?)\(\s*[^)]*\)", css_without_comments, re.I)
    literal_font_sizes = [
        {"value": match.group(1).strip(),
         "line": css_without_comments.count("\n", 0, match.start()) + 1}
        for match in re.finditer(r"(?im)^\s*font-size\s*:\s*([^;]+);", css_without_comments)
    ]

    class_names: set[str] = set()
    id_names: set[str] = set()
    for source in html_sources:
        for value in re.findall(r"\bclass\s*=\s*['\"]([^'\"]*)['\"]", source):
            class_names.update(value.split())
        id_names.update(re.findall(r"\bid\s*=\s*['\"]([^'\"]+)['\"]", source))
    js_text = "\n".join(js_sources)
    selector_candidates: set[str] = set()
    for match in re.finditer(r"([^{}]+)\{", css):
        selector_group = match.group(1).strip()
        if selector_group.startswith("@") or selector_group.startswith("/*"):
            continue
        for selector in selector_group.split(","):
            selector = selector.strip()
            if not selector or selector.startswith("@"):
                continue
            for name in re.findall(r"\.([a-zA-Z_][\w-]*)", selector):
                if name not in class_names and not re.search(
                    r"['\"]" + re.escape(name) + r"['\"]", js_text
                ):
                    selector_candidates.add("." + name)
            for name in re.findall(r"#([a-zA-Z_][\w-]*)", selector):
                if name not in id_names and not re.search(
                    r"['\"]" + re.escape(name) + r"['\"]", consumers
                ):
                    selector_candidates.add("#" + name)

    report = {
        "cssFiles": [str(path.relative_to(ROOT)) for path in CSS_FILES],
        "noRemovedFontReferences": no_removed_font_references,
        "removedFontReferences": removed_font_references,
        "noDuplicateDanaFontStacks": no_duplicate_dana_font_stacks,
        "duplicateDanaFontStacks": duplicate_dana_font_stacks,
        "noCommentedOutCssDeclarations": not commented_out_declarations,
        "commentedOutCssDeclarations": commented_out_declarations,
        "noEmptyCssRules": not empty_css_rules,
        "emptyCssRules": empty_css_rules,
        "noTrailingCssWhitespace": not trailing_css_whitespace,
        "trailingCssWhitespace": trailing_css_whitespace,
        "fontFacesUseSwapAndUniqueWeights": not invalid_font_faces and not duplicate_font_faces,
        "onlyDanaFontFaces": only_dana_font_faces,
        "rtlDirectionOnly": not forbidden_rtl_properties and not unexpected_rtl_properties and not unscoped_rtl_selectors and not missing_rtl_font_files and not rtl_has_motion_query and font_face_count == 10,
        "noForcedRtlInBaseCss": not forced_rtl_layout,
        "forcedRtlSelectorsInBaseCss": forced_rtl_layout,
        "globalMotionSelectors": sorted(set(global_motion_selectors)),
        "componentsIndependentOfBodyAndMain": not component_scope_violations,
        "componentScopeViolations": component_scope_violations,
        "whiteBodyDefault": white_body_default,
        "boundedBackgroundClasses": bounded_panel_classes,
        "noPerComponentZeroRadius": no_component_zero_radius,
        "radius5UsesOneGlobalClass": radius5_rule_valid,
        "mapMarkersStayCircular": map_marker_radius_valid,
        "radiusValuesValid": radius_values_valid,
        "buttonBaseFontSize12px": button_base_font_size_12,
        "buttonBaseFontWeight600": button_base_weight_600,
        "buttonBaseBorderless": button_base_borderless,
        "outlineButtonHasBorder": outline_button_has_border,
        "lightButtonDoesNotControlBorder": light_button_does_not_control_border,
        "greenlightButtonUsesGreenFill": greenlight_button_uses_green_fill,
        "lightButtonUsesNeutralFill": light_button_uses_neutral_fill,
        "outlineHoverStaysTransparent": outline_hover_stays_transparent,
        "navHoverHasNoUnderline": nav_hover_has_no_underline,
        "buttonVariantsKeepSharedDimensions": button_variants_keep_shared_dimensions,
        "buttonVariantsKeepSharedTypography": button_variants_keep_shared_typography,
        "buttonVariantsOnlyColorBorderBackground": button_variants_only_color_border_background,
        "noGlobalPageMotion": not global_motion_selectors,
        "rtlFontFaceCount": font_face_count,
        "fontFacesMissingSwap": invalid_font_faces,
        "duplicateFontFaceFamilyWeights": duplicate_font_faces,
        "forbiddenRtlProperties": forbidden_rtl_properties,
        "physicalRtlDeclarations": physical_rtl_declarations,
        "rtlUsesLogicalLayoutProperties": not physical_rtl_declarations,
        "rtlSafeAreaInsetsUseLogicalEdges": rtl_safe_area_logical_valid,
        "unexpectedRtlProperties": unexpected_rtl_properties,
        "unscopedRtlSelectors": unscoped_rtl_selectors,
        "missingRtlFontFiles": missing_rtl_font_files,
        "newPageDirectionStylesheetMismatches": new_page_direction_mismatches,
        "newPageThemeColorMismatches": theme_color_mismatches,
        "rtlContainsReducedMotionRules": rtl_has_motion_query,
        "skipLinkMotionRespectsReducedMotion": skiplink_motion_accessible,
        "mapPinFallbackValid": map_pin_fallback_valid,
        "mapCountryPositionsValid": map_country_positions_valid,
        "htmlConsumersScanned": len(HTML_FILES),
        "javascriptConsumersScanned": len(JS_FILES),
        "noCentralizedDesignTokens": no_centralized_design_tokens,
        "rootTokenBlocksRemaining": len(root_token_blocks),
        "customPropertyDeclarationsRemaining": len(custom_property_declarations),
        "varReferencesRemaining": len(variable_references),
        "classLocalLiteralColorCount": len(literal_color_values),
        "directFontSizeDeclarations": len(literal_font_sizes),
        "styleValuePolicy": "Colors, sizes, spacing and component values are declared directly in their own selectors; no :root token system or var() references.",
        "unreferencedSelectorCandidates": sorted(selector_candidates),
        "deletionPolicy": "Candidates are advisory only; no CSS is deleted without manual review of legacy, generated, and runtime consumers.",
    }
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 1 if (physical_rtl_declarations or forbidden_rtl_properties or unexpected_rtl_properties or unscoped_rtl_selectors
                  or missing_rtl_font_files or new_page_direction_mismatches or theme_color_mismatches or rtl_has_motion_query
                  or font_face_count != 10 or not only_dana_font_faces or invalid_font_faces or duplicate_font_faces or forced_rtl_layout or not no_centralized_design_tokens or not skiplink_motion_accessible
                  or not map_pin_fallback_valid or not map_country_positions_valid or not rtl_safe_area_logical_valid or global_motion_selectors or component_scope_violations or not white_body_default or not bounded_panel_classes or not no_component_zero_radius or not radius5_rule_valid or not map_marker_radius_valid or not radius_values_valid or not button_base_font_size_12 or not button_base_weight_600 or not button_base_borderless or not outline_button_has_border or not light_button_does_not_control_border or not greenlight_button_uses_green_fill or not light_button_uses_neutral_fill or not outline_hover_stays_transparent or not nav_hover_has_no_underline or not button_variants_keep_shared_dimensions or not button_variants_keep_shared_typography or not button_variants_only_color_border_background or not clean_css_source or not no_removed_font_references or not no_duplicate_dana_font_stacks) else 0


if __name__ == "__main__":
    raise SystemExit(main())
