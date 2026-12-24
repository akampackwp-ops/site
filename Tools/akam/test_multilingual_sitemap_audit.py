#!/usr/bin/env python3
"""Offline regression tests for the AkamPack multilingual sitemap audit."""
from __future__ import annotations

import gzip
import unittest
import xml.etree.ElementTree as ET

import multilingual_sitemap_audit as audit


class SitemapAuditTests(unittest.TestCase):
    def test_normalize_url_removes_query_fragment_and_duplicate_slashes(self):
        self.assertEqual(
            audit.normalize_url("HTTPS://AKAMPACK.COM//en//film/?utm=1#top"),
            "https://akampack.com/en/film/",
        )

    def test_classify_url_uses_explicit_language_prefixes(self):
        self.assertEqual(audit.classify_url("https://akampack.com/en/stretch-film/"), ("en", "/stretch-film/"))
        self.assertEqual(audit.classify_url("https://akampack.com/ar/stretch-film/"), ("ar", "/stretch-film/"))
        self.assertEqual(audit.classify_url("https://akampack.com/stretch-film/"), ("fa", "/stretch-film/"))

    def test_sitemap_url_allowlist_rejects_http_and_foreign_hosts(self):
        for url in ("http://akampack.com/sitemap.xml", "https://evil.example/sitemap.xml", "https://akampack.com.evil.example/sitemap.xml"):
            with self.subTest(url=url), self.assertRaises(ValueError):
                audit.validate_sitemap_url(url)

    def test_sitemap_url_allowlist_rejects_credentials_and_nonstandard_ports(self):
        for url in ("https://user:pass@akampack.com/sitemap.xml", "https://akampack.com:8443/sitemap.xml"):
            with self.subTest(url=url), self.assertRaises(ValueError):
                audit.validate_sitemap_url(url)

    def test_parse_sitemap_index_and_urlset(self):
        index = b'''<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://akampack.com/pages.xml</loc></sitemap></sitemapindex>'''
        kind, entries = audit.parse_sitemap(index)
        self.assertEqual(kind, "sitemapindex")
        self.assertEqual(entries[0]["loc"], "https://akampack.com/pages.xml")
        urlset = b'''<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://akampack.com/en/film/</loc><lastmod>2026-12-01</lastmod></url></urlset>'''
        kind, entries = audit.parse_sitemap(urlset)
        self.assertEqual(kind, "urlset")
        self.assertEqual(entries[0]["lastmod"], "2026-12-01")

    def test_parse_sitemap_rejects_unknown_root(self):
        with self.assertRaises(ValueError):
            audit.parse_sitemap(b"<feed><item /></feed>")

    def test_decode_sitemap_payload_supports_gzip(self):
        payload = gzip.compress(b"<urlset />")
        self.assertEqual(audit.decode_sitemap_payload(payload), b"<urlset />")

    def test_collect_sitemaps_follows_index_and_deduplicates_urls(self):
        documents = {
            "https://akampack.com/index.xml": b'''<sitemapindex><sitemap><loc>https://akampack.com/pages.xml</loc></sitemap></sitemapindex>''',
            "https://akampack.com/pages.xml": b'''<urlset><url><loc>https://akampack.com/en/film/?ref=one</loc></url><url><loc>https://akampack.com/en/film/</loc></url><url><loc>https://other.example/nope/</loc></url></urlset>''',
        }
        urls, records = audit.collect_sitemaps("https://akampack.com/index.xml", fetcher=lambda url: documents[url])
        self.assertEqual([row["url"] for row in urls], ["https://akampack.com/en/film/"])
        self.assertEqual(len(records), 2)

    def test_build_inventory_groups_fa_en_ar_as_candidate_equivalents(self):
        rows = [
            {"url": "https://akampack.com/film/", "lastmod": "", "source_sitemap": "x"},
            {"url": "https://akampack.com/en/film/", "lastmod": "", "source_sitemap": "x"},
            {"url": "https://akampack.com/ar/film/", "lastmod": "", "source_sitemap": "x"},
        ]
        result = audit.build_inventory(rows)
        self.assertEqual(result["language_counts"], {"fa": 1, "en": 1, "ar": 1})
        self.assertEqual(result["route_groups"][0]["languages_found"], ["ar", "en", "fa"])
        self.assertTrue(result["route_groups"][0]["review_required"])

    def test_locale_selection_never_falls_back_to_another_language(self):
        records = audit.localized_demo_records()
        self.assertEqual(audit.select_locale_content(records, "en")["locale"], "en")
        self.assertIsNone(audit.select_locale_content(records, "de"))
        self.assertIsNone(audit.select_locale_content(records, "fr"))

    def test_locale_selection_requires_published_valid_content(self):
        records = audit.localized_demo_records()
        records.append({**records[1], "page_id": "draft", "translation_status": "draft", "verified_at": "9999"})
        self.assertEqual(audit.select_locale_content(records, "en")["page_id"], "demo-en-01")

    def test_hreflang_only_emits_verified_published_same_group_urls(self):
        records = audit.localized_demo_records()
        records.append({
            **records[1], "page_id": "unverified", "locale": "de",
            "canonical_url": "https://akampack.com/de/demo-product/",
        })
        links = audit.build_hreflang_links(records, "demo-product-01")
        self.assertEqual([item["hreflang"] for item in links], ["fa", "en", "ar", "x-default"])
        self.assertEqual(links[-1]["href"], "https://akampack.com/demo-product/")

    def test_hreflang_rejects_untrusted_and_unverified_urls(self):
        records = [{
            "translation_group_id": "g", "translation_status": "published",
            "equivalence_verified": True, "locale": "en",
            "canonical_url": "https://evil.example/page/",
        }]
        self.assertEqual(audit.build_hreflang_links(records, "g"), [])

    def test_translation_group_rejects_duplicate_locales_and_unverified_publication(self):
        records = audit.localized_demo_records()[:2]
        duplicate = {**records[1], "page_id": "duplicate"}
        records.extend([duplicate, {
            **records[0], "page_id": "unverified", "locale": "ar",
            "equivalence_verified": False,
        }])
        errors = audit.validate_translation_group(records)
        self.assertTrue(any("duplicate locale" in error for error in errors))
        self.assertTrue(any("requires verified equivalence" in error for error in errors))


if __name__ == "__main__":
    unittest.main(verbosity=2)
