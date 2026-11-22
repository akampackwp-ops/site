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
LANGUAGES = {"fa": "rtl", "en": "ltr", "ar": "rtl"}
PREFIX_LANGUAGES = {"en": "en", "ar": "ar", "fa": "fa"}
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
    if payload[:2] == b"\\x1f\\x8b":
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


def parse_sitemap(xml_bytes: bytes) -> tuple[str, list[dict[str, str]]]:
    root = ET.fromstring(xml_bytes)
    kind = local_name(root.tag)
    if kind not in {"sitemapindex", "urlset"}:
        raise ValueError(f"Unsupported XML root: {root.tag}")
    entries = []
    for node in root:
        fields = {local_name(child.tag): (child.text or "").strip() for child in node}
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
                    })
        except (OSError, urllib.error.URLError, ET.ParseError, ValueError, gzip.BadGzipFile) as exc:
            errors.append({"sitemap": sitemap_url, "error": str(exc)})
    return sorted(urls.values(), key=lambda row: row["url"]), sitemap_records + errors


def build_inventory(url_rows: list[dict[str, str]]) -> dict:
    grouped: dict[str, dict[str, dict[str, str]]] = defaultdict(dict)
    rows = []
    for row in url_rows:
        language, route_key = classify_url(row["url"])
        grouped[route_key].setdefault(language, row)
        rows.append({**row, "language": language, "direction": LANGUAGES[language], "route_key": route_key})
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
    return {
        "source": DEFAULT_SITEMAP,
        "unique_url_count": len(rows),
        "language_counts": {lang: counts.get(lang, 0) for lang in LANGUAGES},
        "sitemap_and_errors": [],
        "urls": rows,
        "route_groups": matches,
        "notes": [
            "Language assignment is route-prefix based: /en/ and /ar/ are explicit; unprefixed URLs are classified as fa by the current site convention.",
            "Matching route keys are candidates only; identical paths do not prove equivalent translated content.",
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
        errors.append("locale must be fa, en, or ar")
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
            and is_site_url(url)
            and urllib.parse.urlsplit(url).scheme == "https"
            and locale not in valid
        ):
            valid[locale] = normalize_url(url)
    links = [
        {"hreflang": locale, "href": valid[locale]}
        for locale in ("fa", "en", "ar") if locale in valid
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
        fields = ["url", "language", "direction", "route_key", "lastmod", "source_sitemap"]
        writer = csv.DictWriter(handle, fieldnames=fields)
        writer.writeheader()
        writer.writerows(result["urls"])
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
        "sitemaps_read": sum(item.get("type") in {"sitemapindex", "urlset"} for item in records),
        "errors": [item for item in records if "error" in item],
        "output_dir": str(args.output_dir),
    }, ensure_ascii=False, indent=2))
    return 0 if urls and not any("error" in item for item in records) else 1


if __name__ == "__main__":
    raise SystemExit(main())
