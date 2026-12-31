#!/usr/bin/env python3
"""Build a reproducible, read-only multilingual URL inventory from XML sitemaps."""
from __future__ import annotations

import argparse
import csv
import gzip
import io
import json
import re
import sys
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from collections import Counter, defaultdict
from pathlib import Path

SITE_HOST = "akampack.com"
DEFAULT_SITEMAP = "https://akampack.com/sitemap_index.xml"
LANGUAGES = {
    "fa": "rtl",
    "en": "ltr",
    "ar": "rtl",
    "ru": "ltr",
    "fr-FR": "ltr",
    "tr-TR": "ltr",
    "zh-CN": "ltr",
}
PREFIX_LANGUAGES = {
    "fa": "fa",
    "en": "en",
    "ar": "ar",
    "ru": "ru",
    "fr": "fr-FR",
    "tr": "tr-TR",
    "zh": "zh-CN",
}
USER_AGENT = "AkamPack-Multilingual-Audit/1.0"
MAX_SITEMAPS = 200
MAX_SITEMAP_BYTES = 20_000_000
ALLOWED_HOSTS = {SITE_HOST, "www." + SITE_HOST}


def local_name(tag: str) -> str:
    return tag.rsplit("}", 1)[-1].lower()


def is_site_url(url: str) -> bool:
    host = (urllib.parse.urlsplit(url).hostname or "").lower()
    return host in {SITE_HOST, "www." + SITE_HOST}


def normalize_url(url: str) -> str:
    parts = urllib.parse.urlsplit(url.strip())
    path = re.sub(r"/{2,}", "/", parts.path or "/")
    if path != "/":
        path = path.rstrip("/") + "/"
    return urllib.parse.urlunsplit((parts.scheme.lower(), parts.netloc.lower(), path, "", ""))


def classify_url(url: str) -> tuple[str, str]:
    parts = urllib.parse.urlsplit(url)
    segments = [urllib.parse.unquote(item).lower() for item in parts.path.split("/") if item]
    if segments and segments[0] in PREFIX_LANGUAGES:
        language = PREFIX_LANGUAGES[segments[0]]
        key_segments = segments[1:]
    else:
        language = "fa"
        key_segments = segments
    route_key = "/" + "/".join(key_segments) + ("/" if key_segments else "")
    return language, route_key


LANGUAGE_HREFLANG = {
    "fa": "fa",
    "en": "en",
    "ar": "ar",
    "ru": "ru",
    "fr-FR": "fr-FR",
    "tr-TR": "tr-TR",
    "zh-CN": "zh-CN",
}
HREFLANG_LANGUAGE = {value: key for key, value in LANGUAGE_HREFLANG.items()}
HREFLANG_LANGUAGE["fa-IR"] = "fa"  # Accept the older regional tag while emitting the CMS canonical "fa".


def is_safe_hreflang_url(url: str) -> bool:
    """Accept only canonical HTTPS URLs on the site host and standard port."""
    try:
        parts = urllib.parse.urlsplit(url)
        return (
            parts.scheme.lower() == "https"
            and (parts.hostname or "").lower() in ALLOWED_HOSTS
            and parts.username is None
            and parts.password is None
            and parts.port in (None, 443)
        )
    except ValueError:
        return False


def validate_sitemap_url(url: str) -> None:
    """Allow only HTTPS sitemap URLs on the official host and default port."""
    parts = urllib.parse.urlsplit(url)
    host = (parts.hostname or "").lower()
    if (
        parts.scheme.lower() != "https"
        or host not in ALLOWED_HOSTS
        or parts.username is not None
        or parts.password is not None
        or parts.port not in (None, 443)
    ):
        raise ValueError(f"Refusing sitemap URL outside the HTTPS {SITE_HOST} allowlist: {url}")


class SameHostRedirectHandler(urllib.request.HTTPRedirectHandler):
    """Prevent urllib from following sitemap redirects to untrusted hosts."""

    def redirect_request(self, request, response, code, message, headers, new_url):
        validate_sitemap_url(new_url)
        return super().redirect_request(request, response, code, message, headers, new_url)


def decode_sitemap_payload(payload: bytes, source_url: str = "") -> bytes:
    """Decode optional gzip content while bounding both compressed and expanded bytes."""
    if len(payload) > MAX_SITEMAP_BYTES:
        raise ValueError(f"Sitemap exceeds {MAX_SITEMAP_BYTES // 1_000_000} MB: {source_url}")
    if payload[:2] == b"\x1f\x8b":
        with gzip.GzipFile(fileobj=io.BytesIO(payload)) as compressed:
            payload = compressed.read(MAX_SITEMAP_BYTES + 1)
        if len(payload) > MAX_SITEMAP_BYTES:
            raise ValueError(f"Expanded sitemap exceeds {MAX_SITEMAP_BYTES // 1_000_000} MB: {source_url}")
    return payload


def fetch_xml(url: str, timeout: int = 20) -> bytes:
    validate_sitemap_url(url)
    request = urllib.request.Request(url, headers={"User-Agent": USER_AGENT, "Accept": "application/xml,text/xml,*/*"})
    opener = urllib.request.build_opener(SameHostRedirectHandler())
    with opener.open(request, timeout=timeout) as response:
        payload = response.read(MAX_SITEMAP_BYTES + 1)
        return decode_sitemap_payload(payload, url)


def parse_sitemap(xml_bytes: bytes) -> tuple[str, list[dict[str, object]]]:
    root = ET.fromstring(xml_bytes)
    kind = local_name(root.tag)
    if kind not in {"sitemapindex", "urlset"}:
        raise ValueError(f"Unsupported XML root: {root.tag}")
    entries: list[dict[str, object]] = []
    for node in root:
        fields: dict[str, object] = {}
        alternates = []
        for child in node:
            name = local_name(child.tag)
            if name == "link" and (child.attrib.get("rel", "").lower() == "alternate"):
                alternates.append({
                    "hreflang": child.attrib.get("hreflang", "").strip(),
                    "href": child.attrib.get("href", "").strip(),
                })
            else:
                fields[name] = (child.text or "").strip()
        if alternates:
            fields["alternates"] = alternates
        if fields.get("loc"):
            entries.append(fields)
    return kind, entries


def collect_sitemaps(start_url: str, fetcher=fetch_xml) -> tuple[list[dict[str, str]], list[dict[str, str]]]:
    pending = [start_url]
    visited: set[str] = set()
    urls: dict[str, dict[str, str]] = {}
    sitemap_records: list[dict[str, str]] = []
    errors: list[dict[str, str]] = []
    while pending:
        sitemap_url = pending.pop(0)
        if sitemap_url in visited:
            continue
        if len(visited) >= MAX_SITEMAPS:
            errors.append({"sitemap": sitemap_url, "error": f"Safety limit ({MAX_SITEMAPS}) reached"})
            break
        visited.add(sitemap_url)
        try:
            kind, entries = parse_sitemap(fetcher(sitemap_url))
            sitemap_records.append({"sitemap": sitemap_url, "type": kind, "entries": str(len(entries))})
            for item in entries:
                loc = urllib.parse.urljoin(sitemap_url, item["loc"])
                if kind == "sitemapindex":
                    pending.append(loc)
                else:
                    if not is_site_url(loc):
                        continue
                    normalized = normalize_url(loc)
                    urls.setdefault(normalized, {
                        "url": normalized,
                        "lastmod": item.get("lastmod", ""),
                        "source_sitemap": sitemap_url,
                        "alternates": item.get("alternates", []),
                    })
        except (OSError, urllib.error.URLError, ET.ParseError, ValueError, gzip.BadGzipFile) as exc:
            errors.append({"sitemap": sitemap_url, "error": str(exc)})
    return sorted(urls.values(), key=lambda row: row["url"]), sitemap_records + errors


def build_inventory(url_rows: list[dict[str, object]]) -> dict:
    grouped: dict[str, dict[str, dict[str, object]]] = defaultdict(dict)
    normalized_source: dict[str, dict[str, object]] = {}
    parsed_alternates: dict[str, dict[str, str]] = {}
    parsed_x_default: dict[str, str] = {}
    issues_by_url: dict[str, list[str]] = {}

    for row in url_rows:
        url = normalize_url(str(row["url"]))
        normalized_source.setdefault(url, row)
        language, _ = classify_url(url)
        alternates: dict[str, str] = {}
        x_default = ""
        issues: list[str] = []
        raw_alternates = row.get("alternates", [])
        if isinstance(raw_alternates, list):
            for alternate in raw_alternates:
                if not isinstance(alternate, dict):
                    issues.append("alternate entry is not an object")
                    continue
                hreflang = str(alternate.get("hreflang", "")).strip()
                href = str(alternate.get("href", "")).strip()
                if not hreflang or not href:
                    issues.append("alternate is missing hreflang or href")
                    continue
                if not is_safe_hreflang_url(href):
                    issues.append(f"untrusted or non-HTTPS alternate URL: {hreflang}")
                    continue
                normalized_href = normalize_url(href)
                if hreflang == "x-default":
                    if x_default:
                        issues.append("duplicate x-default alternate")
                    x_default = normalized_href
                    continue
                if hreflang not in HREFLANG_LANGUAGE:
                    issues.append(f"unsupported hreflang locale: {hreflang}")
                    continue
                canonical_hreflang = LANGUAGE_HREFLANG[HREFLANG_LANGUAGE[hreflang]]
                if canonical_hreflang in alternates:
                    issues.append(f"duplicate hreflang locale: {canonical_hreflang}")
                    continue
                alternates[canonical_hreflang] = normalized_href
        parsed_alternates[url] = alternates
        parsed_x_default[url] = x_default
        issues_by_url[url] = issues

    rows = []
    hreflang_groups: dict[tuple[str, ...], dict[str, object]] = {}
    for url, row in normalized_source.items():
        language, route_key = classify_url(url)
        grouped[route_key].setdefault(language, row)
        alternates = parsed_alternates.get(url, {})
        x_default = parsed_x_default.get(url, "")
        issues = issues_by_url.get(url, [])
        if not is_safe_hreflang_url(url):
            issues.append("sitemap URL is not an allowed HTTPS site URL")
        expected_locale = LANGUAGE_HREFLANG[language]
        if alternates and alternates.get(expected_locale) != url:
            issues.append(f"missing or incorrect self-reference for {expected_locale}")
        for alternate_locale, alternate_url in alternates.items():
            if alternate_url not in normalized_source:
                issues.append(f"alternate target is absent from fetched sitemaps: {alternate_locale}")
                continue
            reciprocal_locale = expected_locale
            reciprocal = parsed_alternates.get(alternate_url, {})
            if reciprocal.get(reciprocal_locale) != url:
                issues.append(f"alternate is not reciprocal: {alternate_locale}")
        if x_default and alternates.get("fa") != x_default:
            issues.append("x-default does not match the Persian alternate")
        rows.append({
            **row,
            "url": url,
            "language": language,
            "direction": LANGUAGES[language],
            "route_key": route_key,
            "hreflang_alternates": alternates,
            "hreflang_x_default": x_default,
            "hreflang_issues": sorted(set(issues)),
        })
        group_urls = tuple(sorted({url, *alternates.values()}))
        if len(group_urls) > 1:
            group = hreflang_groups.setdefault(group_urls, {
                "urls": list(group_urls),
                "source_urls": [],
                "languages": alternates,
            })
            group["source_urls"].append(url)

    matches = []
    for route_key, locales in sorted(grouped.items()):
        available = sorted(locales)
        matches.append({
            "route_key": route_key,
            "translation_group_id": "",
            "languages_found": available,
            "candidate_equivalents": {lang: locales[lang]["url"] for lang in available},
            "missing_languages": sorted(set(LANGUAGES) - set(available)),
            "match_status": "same_route_candidate" if len(available) > 1 else "unpaired_route",
            "review_required": True,
        })
    counts = Counter(row["language"] for row in rows)
    issue_count = sum(len(row["hreflang_issues"]) for row in rows)
    return {
        "source": DEFAULT_SITEMAP,
        "unique_url_count": len(rows),
        "language_counts": {lang: counts.get(lang, 0) for lang in LANGUAGES},
        "hreflang_relationship_groups": list(hreflang_groups.values()),
        "hreflang_issue_count": issue_count,
        "sitemap_and_errors": [],
        "urls": rows,
        "route_groups": matches,
        "notes": [
            "Language assignment is route-prefix based: /en/ and /ar/ are explicit; unprefixed URLs are classified as fa by the current site convention.",
            "Matching route keys are candidates only; identical paths do not prove equivalent translated content.",
            "The actual xhtml:link hreflang relationships are audited independently, so translated pages may use different slugs.",
            "Hreflang links must be reciprocal, self-referencing, HTTPS, and hosted on the official site.",
            "A missing language means no URL with the same normalized route key was found in the fetched sitemap, not that no translation exists.",
            "Translation group IDs remain blank until a human verifies page equivalence.",
        ],
    }


CONTENT_FIELDS = ("title", "excerpt", "body", "media_alt")
SEO_FIELDS = ("seo_title", "meta_description", "focus_keyword", "social_title", "social_description", "og_image")


def validate_locale_content(record: dict) -> list[str]:
    """Validate one language-specific content record."""
    errors = []
    locale = record.get("locale")
    if locale not in LANGUAGES:
        errors.append("locale must be one of the configured AkamPack locales")
    if not isinstance(record.get("translation_group_id"), str) or not record.get("translation_group_id", "").strip():
        errors.append("translation_group_id is required")
    for field in CONTENT_FIELDS:
        if field in record and not isinstance(record[field], str):
            errors.append(f"{field} must be a string")
    media = record.get("media", [])
    if not isinstance(media, list):
        errors.append("media must be a list")
    else:
        for item in media:
            if not isinstance(item, dict) or not isinstance(item.get("asset_id"), str):
                errors.append("each media item requires an asset_id")
                continue
            for key in ("alt", "caption", "credit"):
                if key in item and not isinstance(item[key], str):
                    errors.append(f"media.{key} must be a string")
    seo = record.get("seo", {})
    if not isinstance(seo, dict):
        errors.append("seo must be an object")
    else:
        for field in SEO_FIELDS:
            if field in seo and not isinstance(seo[field], str):
                errors.append(f"seo.{field} must be a string")
    return errors


def select_locale_content(records: list[dict], requested_locale: str) -> dict | None:
    """Never return another language as a silent fallback."""
    if requested_locale not in LANGUAGES:
        return None
    candidates = [
        item for item in records
        if item.get("locale") == requested_locale
        and item.get("translation_status") == "published"
        and not validate_locale_content(item)
    ]
    if not candidates:
        return None
    return sorted(candidates, key=lambda item: item.get("verified_at", ""), reverse=True)[0]


def build_hreflang_links(records: list[dict], requested_group: str) -> list[dict[str, str]]:
    """Emit only verified, published, same-group URLs on the official host."""
    valid = {}
    for item in records:
        locale = item.get("locale")
        url = item.get("canonical_url", "")
        if (
            item.get("translation_group_id") == requested_group
            and item.get("translation_status") == "published"
            and item.get("equivalence_verified") is True
            and locale in LANGUAGES
            and is_safe_hreflang_url(url)
            and locale not in valid
        ):
            valid[locale] = normalize_url(url)
    links = [
        {"hreflang": LANGUAGE_HREFLANG[locale], "href": valid[locale]}
        for locale in LANGUAGE_HREFLANG if locale in valid
    ]
    if "fa" in valid:
        links.append({"hreflang": "x-default", "href": valid["fa"]})
    return links



def validate_translation_group(records: list[dict]) -> list[str]:
    """Validate CMS translation-group uniqueness and publication constraints."""
    errors = []
    seen_locales = set()
    for record in records:
        locale = record.get("locale")
        if locale not in LANGUAGES:
            errors.append("invalid locale in translation group")
            continue
        if locale in seen_locales:
            errors.append(f"duplicate locale in translation group: {locale}")
        seen_locales.add(locale)
        errors.extend(validate_locale_content(record))
        if record.get("translation_status") == "published" and record.get("equivalence_verified") is not True:
            errors.append(f"published translation requires verified equivalence: {locale}")
        if record.get("translation_status") == "published" and not record.get("canonical_url"):
            errors.append(f"published translation requires canonical_url: {locale}")
    return errors


def localized_demo_records() -> list[dict]:
    """Small synthetic fixtures; not live company copy or production records."""
    return [
        {
            "page_id": "demo-fa-01", "translation_group_id": "demo-product-01",
            "locale": "fa", "translation_status": "published", "equivalence_verified": True,
            "canonical_url": "https://akampack.com/demo-product/",
            "title": "نمونه معرفی محصول", "excerpt": "متن آزمایشی فارسی",
            "body": "این متن صرفاً برای آزمون چندزبانه است.",
            "media": [{"asset_id": "demo-asset-01", "alt": "تصویر آزمایشی محصول"}],
            "seo": {"seo_title": "نمونه محصول | آکام‌پک", "meta_description": "توضیح آزمایشی فارسی"},
        },
        {
            "page_id": "demo-en-01", "translation_group_id": "demo-product-01",
            "locale": "en", "translation_status": "published", "equivalence_verified": True,
            "canonical_url": "https://akampack.com/en/demo-product/",
            "title": "Sample product overview", "excerpt": "Synthetic English test copy",
            "body": "This content is synthetic and used only for locale validation.",
            "media": [{"asset_id": "demo-asset-01", "alt": "Sample product image"}],
            "seo": {"seo_title": "Sample product | AkamPack", "meta_description": "Synthetic English description"},
        },
        {
            "page_id": "demo-ar-01", "translation_group_id": "demo-product-01",
            "locale": "ar", "translation_status": "published", "equivalence_verified": True,
            "canonical_url": "https://akampack.com/ar/demo-product/",
            "title": "نموذج تعريف بالمنتج", "excerpt": "نص تجريبي باللغة العربية",
            "body": "هذا محتوى اصطناعي لاختبار تعدد اللغات فقط.",
            "media": [{"asset_id": "demo-asset-01", "alt": "صورة منتج تجريبية"}],
            "seo": {"seo_title": "منتج تجريبي | أكام باك", "meta_description": "وصف عربي تجريبي"},
        },
    ]


def write_outputs(result: dict, output_dir: Path, sitemap_records: list[dict[str, str]]) -> None:
    output_dir.mkdir(parents=True, exist_ok=True)
    result["sitemap_and_errors"] = sitemap_records
    (output_dir / "multilingual-url-inventory.json").write_text(
        json.dumps(result, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    with (output_dir / "multilingual-url-inventory.csv").open("w", newline="", encoding="utf-8-sig") as handle:
        fields = ["url", "language", "direction", "route_key", "lastmod", "source_sitemap", "hreflang_alternates", "hreflang_x_default", "hreflang_issues"]
        writer = csv.DictWriter(handle, fieldnames=fields)
        writer.writeheader()
        for row in result["urls"]:
            writer.writerow({
                "url": row["url"],
                "language": row["language"],
                "direction": row["direction"],
                "route_key": row["route_key"],
                "lastmod": row.get("lastmod", ""),
                "source_sitemap": row.get("source_sitemap", ""),
                "hreflang_alternates": json.dumps(row.get("hreflang_alternates", {}), ensure_ascii=False),
                "hreflang_x_default": row.get("hreflang_x_default", ""),
                "hreflang_issues": "|".join(row.get("hreflang_issues", [])),
            })
    with (output_dir / "translation-route-candidates.csv").open("w", newline="", encoding="utf-8-sig") as handle:
        fields = ["route_key", "translation_group_id", "languages_found", "candidate_equivalents", "missing_languages", "match_status", "review_required"]
        writer = csv.DictWriter(handle, fieldnames=fields)
        writer.writeheader()
        for row in result["route_groups"]:
            writer.writerow({**row, "languages_found": "|".join(row["languages_found"]),
                "candidate_equivalents": json.dumps(row["candidate_equivalents"], ensure_ascii=False),
                "missing_languages": "|".join(row["missing_languages"])})


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--sitemap", default=DEFAULT_SITEMAP)
    parser.add_argument("--output-dir", type=Path, default=Path("artifacts/multilingual-audit"))
    args = parser.parse_args()
    try:
        urls, records = collect_sitemaps(args.sitemap)
    except Exception as exc:
        print(f"Unable to read sitemap index: {exc}", file=sys.stderr)
        return 2
    result = build_inventory(urls)
    write_outputs(result, args.output_dir, records)
    print(json.dumps({
        "unique_url_count": result["unique_url_count"],
        "language_counts": result["language_counts"],
        "hreflang_relationship_groups": len(result["hreflang_relationship_groups"]),
        "hreflang_issue_count": result["hreflang_issue_count"],
        "sitemaps_read": sum(item.get("type") in {"sitemapindex", "urlset"} for item in records),
        "errors": [item for item in records if "error" in item],
        "output_dir": str(args.output_dir),
    }, ensure_ascii=False, indent=2))
    return 0 if urls and not any("error" in item for item in records) and result["hreflang_issue_count"] == 0 else 1


if __name__ == "__main__":
    raise SystemExit(main())
