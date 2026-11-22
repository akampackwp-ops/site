#!/usr/bin/env python3
"""Offline regression tests for the multilingual sitemap inventory utility."""
from __future__ import annotations

import gzip
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "documents" / "akam" / "website-development" / "tools"))

import multilingual_sitemap_audit as audit


class MultilingualSitemapAuditTests(unittest.TestCase):
    def test_url_normalization_removes_query_and_fragment(self):
        self.assertEqual(
            audit.normalize_url("HTTPS://AKAMPACK.COM/en/products/stretch/?utm_source=x#top"),
            "https://akampack.com/en/products/stretch/",
        )

    def test_language_and_direction_follow_route_prefix(self):
        self.assertEqual(audit.classify_url("https://akampack.com/en/products/"), ("en", "/products/"))
        self.assertEqual(audit.classify_url("https://akampack.com/ar/products/"), ("ar", "/products/"))
        self.assertEqual(audit.classify_url("https://akampack.com/products/"), ("fa", "/products/"))

    def test_nested_sitemap_index_is_expanded_and_urls_deduplicated(self):
        index = b"""<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
          <sitemap><loc>https://akampack.com/page-sitemap.xml</loc></sitemap>
          <sitemap><loc>https://akampack.com/post-sitemap.xml</loc></sitemap>
        </sitemapindex>"""
        pages = b"""<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
          <url><loc>https://akampack.com/products/</loc><lastmod>2026-10-14</lastmod></url>
          <url><loc>https://akampack.com/en/products/</loc></url>
        </urlset>"""
        posts = b"""<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
          <url><loc>https://akampack.com/products/?ref=duplicate</loc></url>
          <url><loc>https://akampack.com/ar/products/</loc></url>
          <url><loc>https://external.example/products/</loc></url>
        </urlset>"""
        payloads = {
            audit.DEFAULT_SITEMAP: index,
            "https://akampack.com/page-sitemap.xml": pages,
            "https://akampack.com/post-sitemap.xml": posts,
        }
        urls, records = audit.collect_sitemaps(audit.DEFAULT_SITEMAP, fetcher=lambda url: payloads[url])
        self.assertEqual(len(urls), 3)
        self.assertEqual(len(records), 3)
        result = audit.build_inventory(urls)
        self.assertEqual(result["language_counts"], {"fa": 1, "en": 1, "ar": 1})
        self.assertEqual(result["route_groups"][0]["languages_found"], ["ar", "en", "fa"])
        self.assertTrue(result["route_groups"][0]["review_required"])
        self.assertEqual(result["route_groups"][0]["translation_group_id"], "")

    def test_external_sitemap_host_is_rejected(self):
        with self.assertRaises(ValueError):
            audit.fetch_xml("https://example.com/sitemap.xml")

    def test_sitemap_urls_require_https_official_host_and_default_port(self):
        for url in (
            "http://akampack.com/sitemap.xml",
            "https://evil.example/sitemap.xml",
            "https://akampack.com.evil.example/sitemap.xml",
            "https://user@akampack.com/sitemap.xml",
            "https://akampack.com:8443/sitemap.xml",
        ):
            with self.subTest(url=url), self.assertRaises(ValueError):
                audit.validate_sitemap_url(url)
        audit.validate_sitemap_url("https://www.akampack.com/sitemap.xml")

    def test_redirect_handler_rejects_external_redirect_target(self):
        handler = audit.SameHostRedirectHandler()
        with self.assertRaises(ValueError):
            handler.redirect_request(None, None, 302, "Found", {}, "https://evil.example/steal.xml")

    def test_gzip_payload_is_decoded(self):
        original = b"<urlset></urlset>"
        self.assertEqual(audit.decode_sitemap_payload(gzip.compress(original), "fixture.xml"), original)

    def test_gzip_expansion_is_bounded(self):
        compressed = gzip.compress(b"x" * (audit.MAX_SITEMAP_BYTES + 1))
        with self.assertRaisesRegex(ValueError, "Expanded sitemap exceeds"):
            audit.decode_sitemap_payload(compressed, "fixture.xml")

    def test_raw_sitemap_payload_is_bounded(self):
        with self.assertRaisesRegex(ValueError, "Sitemap exceeds"):
            audit.decode_sitemap_payload(b"x" * (audit.MAX_SITEMAP_BYTES + 1), "fixture.xml")

    def test_content_and_media_fields_are_validated_per_locale(self):
        record = {
            "locale": "fa",
            "translation_group_id": "group-1",
            "title": "عنوان فارسی",
            "excerpt": "خلاصه",
            "body": "متن",
            "media": [{"asset_id": "asset-1", "alt": "تصویر محصول", "caption": "محصول"}],
            "seo": {"seo_title": "عنوان سئو", "meta_description": "توضیح متا"},
        }
        self.assertEqual(audit.validate_locale_content(record), [])
        record["media"] = [{"alt": "missing asset id"}]
        self.assertTrue(audit.validate_locale_content(record))

    def test_seo_fields_are_independent_and_type_checked(self):
        record = {
            "locale": "en",
            "translation_group_id": "group-2",
            "seo": {"seo_title": "Stretch Film", "meta_description": "Packaging film", "focus_keyword": "stretch film"},
        }
        self.assertEqual(audit.validate_locale_content(record), [])
        record["seo"]["meta_description"] = ["not", "a", "string"]
        self.assertIn("seo.meta_description must be a string", audit.validate_locale_content(record))

    def test_fallback_never_serves_a_different_language(self):
        records = [
            {"locale": "fa", "translation_group_id": "g", "translation_status": "published", "title": "فارسی"},
            {"locale": "en", "translation_group_id": "g", "translation_status": "published", "title": "English"},
            {"locale": "ar", "translation_group_id": "g", "translation_status": "draft", "title": "عربي"},
        ]
        self.assertEqual(audit.select_locale_content(records, "ar"), None)
        self.assertEqual(audit.select_locale_content(records, "en")["title"], "English")
        self.assertEqual(audit.select_locale_content(records, "de"), None)

    def test_hreflang_requires_verified_published_same_group_urls(self):
        records = [
            {"translation_group_id": "g", "locale": "fa", "translation_status": "published", "equivalence_verified": True, "canonical_url": "https://akampack.com/products/"},
            {"translation_group_id": "g", "locale": "en", "translation_status": "published", "equivalence_verified": True, "canonical_url": "https://akampack.com/en/products/"},
            {"translation_group_id": "g", "locale": "ar", "translation_status": "draft", "equivalence_verified": True, "canonical_url": "https://akampack.com/ar/products/"},
            {"translation_group_id": "other", "locale": "ar", "translation_status": "published", "equivalence_verified": True, "canonical_url": "https://akampack.com/ar/other/"},
            {"translation_group_id": "g", "locale": "ar", "translation_status": "published", "equivalence_verified": False, "canonical_url": "https://akampack.com/ar/products/"},
            {"translation_group_id": "g", "locale": "ar", "translation_status": "published", "equivalence_verified": True, "canonical_url": "https://evil.example/ar/products/"},
        ]
        links = audit.build_hreflang_links(records, "g")
        self.assertEqual(links, [
            {"hreflang": "fa", "href": "https://akampack.com/products/"},
            {"hreflang": "en", "href": "https://akampack.com/en/products/"},
            {"hreflang": "x-default", "href": "https://akampack.com/products/"},
        ])


    def test_synthetic_fa_en_ar_records_validate_and_have_independent_seo(self):
        records = audit.localized_demo_records()
        self.assertEqual([item["locale"] for item in records], ["fa", "en", "ar"])
        self.assertEqual(audit.validate_translation_group(records), [])
        self.assertEqual(len({item["seo"]["seo_title"] for item in records}), 3)
        self.assertEqual(len({item["media"][0]["alt"] for item in records}), 3)
        self.assertEqual(
            [item["href"] for item in audit.build_hreflang_links(records, "demo-product-01")],
            [
                "https://akampack.com/demo-product/",
                "https://akampack.com/en/demo-product/",
                "https://akampack.com/ar/demo-product/",
                "https://akampack.com/demo-product/",
            ],
        )

    def test_translation_group_rejects_duplicate_locale_and_unverified_publish(self):
        records = audit.localized_demo_records()
        records.append(dict(records[0], page_id="duplicate-fa"))
        records[1]["equivalence_verified"] = False
        errors = audit.validate_translation_group(records)
        self.assertIn("duplicate locale in translation group: fa", errors)
        self.assertIn("published translation requires verified equivalence: en", errors)


if __name__ == "__main__":
    unittest.main()
