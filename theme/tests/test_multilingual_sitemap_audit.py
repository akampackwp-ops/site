#!/usr/bin/env python3
"""Offline regression tests for the multilingual sitemap inventory utility."""
from __future__ import annotations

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


if __name__ == "__main__":
    unittest.main()
