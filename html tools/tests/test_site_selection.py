import tempfile
import unittest
from pathlib import Path

import sys
sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from html_tools import resolve_site_root


class SiteSelectionTests(unittest.TestCase):
    def test_resolves_folder_name_under_sites_root(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root / "brandx" / "docs-brand").mkdir(parents=True)
            self.assertEqual(resolve_site_root("brandx", root), (root / "brandx").resolve())

    def test_rejects_path_instead_of_folder_name(self):
        with tempfile.TemporaryDirectory() as temp:
            with self.assertRaises(SystemExit):
                resolve_site_root("../brandx", temp)

    def test_rejects_missing_site(self):
        with tempfile.TemporaryDirectory() as temp:
            with self.assertRaises(SystemExit):
                resolve_site_root("missing", temp)


if __name__ == "__main__":
    unittest.main()
