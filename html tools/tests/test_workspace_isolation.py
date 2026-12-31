import json
import sys
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

HERE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(HERE))
import html_tools


class WorkspaceIsolationTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.tool_dir = self.root / "html tools"
        self.tool_dir.mkdir()
        self.patch = patch.object(html_tools, "TOOL_DIR", self.tool_dir)
        self.patch.start()

    def tearDown(self):
        self.patch.stop()
        self.temp.cleanup()

    def test_migrates_legacy_ignored_workspace_and_rewrites_active_pointer(self):
        legacy = self.root / "akampack" / "html tools"
        old_workspace = legacy / "workspaces" / "brandx"
        (old_workspace / "output" / "pages").mkdir(parents=True)
        (legacy / "references").mkdir()
        (legacy / "references" / "hero.png").write_bytes(b"reference")
        (old_workspace / "output" / "pages" / "home.html").write_text("existing", encoding="utf-8")
        html_tools.write_json(old_workspace / "project.json", {"workspace_dir": str(old_workspace)})
        html_tools.write_json(legacy / "project.json", {"workspace_dir": str(old_workspace), "site_root": str(self.root / "brandx")})

        conflicts = html_tools.migrate_legacy_workspace()

        new_workspace = self.tool_dir / "workspaces" / "brandx"
        active = json.loads((self.tool_dir / "project.json").read_text(encoding="utf-8"))
        saved = json.loads((new_workspace / "project.json").read_text(encoding="utf-8"))
        self.assertEqual(conflicts, [])
        self.assertEqual(Path(active["workspace_dir"]), new_workspace)
        self.assertEqual(Path(saved["workspace_dir"]), new_workspace)
        self.assertEqual((new_workspace / "output" / "pages" / "home.html").read_text(encoding="utf-8"), "existing")
        self.assertEqual((self.tool_dir / "references" / "hero.png").read_bytes(), b"reference")
        self.assertFalse(legacy.exists())

    def test_legacy_migration_never_overwrites_existing_destination(self):
        legacy = self.root / "akampack" / "html tools"
        (legacy / "references").mkdir(parents=True)
        (legacy / "references" / "hero.png").write_bytes(b"old")
        (self.tool_dir / "references").mkdir(parents=True)
        (self.tool_dir / "references" / "hero.png").write_bytes(b"new")

        conflicts = html_tools.migrate_legacy_workspace()

        self.assertEqual((self.tool_dir / "references" / "hero.png").read_bytes(), b"new")
        self.assertIn(str(legacy / "references" / "hero.png"), conflicts)
        self.assertEqual((legacy / "references" / "hero.png").read_bytes(), b"old")

    def test_repository_and_default_base_paths_match_sibling_layout(self):
        self.assertEqual(html_tools.repository_root(), self.root)
        self.assertEqual(html_tools.default_base_site_root(), self.root / "akampack")

    def test_default_site_selection_uses_repo_root_and_sibling_akampack(self):
        (self.root / "brandx" / "docs-brand").mkdir(parents=True)
        (self.root / "akampack" / "assets").mkdir(parents=True)
        args = SimpleNamespace(folder_name="brandx", sites_root=None, base_site=None)
        html_tools.select_site(args)
        active = json.loads((self.tool_dir / "project.json").read_text(encoding="utf-8"))
        self.assertEqual(Path(active["site_root"]), (self.root / "brandx").resolve())
        self.assertEqual(Path(active["base_site_root"]), (self.root / "akampack").resolve())

    def test_each_site_gets_a_persistent_independent_workspace(self):
        first = html_tools.project_workspace_for("brandx")
        html_tools.ensure_workspace(first)
        (first / "output" / "pages" / "home.html").write_text("brandx", encoding="utf-8")
        html_tools.write_json(self.tool_dir / "project.json", {"workspace_dir": str(first)})

        self.assertEqual(html_tools.workspace_root(), first)
        second = html_tools.project_workspace_for("brandy")
        html_tools.ensure_workspace(second)
        (second / "output" / "pages" / "home.html").write_text("brandy", encoding="utf-8")
        html_tools.write_json(self.tool_dir / "project.json", {"workspace_dir": str(second)})

        self.assertEqual(html_tools.workspace_root(), second)
        self.assertNotEqual(first, second)
        self.assertEqual((first / "output" / "pages" / "home.html").read_text(encoding="utf-8"), "brandx")
        self.assertEqual((second / "output" / "pages" / "home.html").read_text(encoding="utf-8"), "brandy")

    def test_select_site_persists_project_config_in_its_workspace(self):
        sites = self.root / "sites"
        (sites / "brandx" / "docs-brand").mkdir(parents=True)
        (sites / "brandx" / "media").mkdir()
        args = SimpleNamespace(folder_name="brandx", sites_root=str(sites), base_site=str(self.root / "akampack"))
        html_tools.select_site(args)

        workspace = self.tool_dir / "workspaces" / "brandx"
        active = json.loads((self.tool_dir / "project.json").read_text(encoding="utf-8"))
        saved = json.loads((workspace / "project.json").read_text(encoding="utf-8"))
        self.assertEqual(Path(active["workspace_dir"]).resolve(), workspace.resolve())
        self.assertEqual(Path(saved["site_root"]).resolve(), (sites / "brandx").resolve())
        self.assertTrue((workspace / "references").is_dir())
        self.assertTrue((workspace / "output" / "pages").is_dir())

    def test_page_creation_writes_only_to_active_brand_workspace(self):
        workspace = html_tools.project_workspace_for("brandx")
        html_tools.ensure_workspace(workspace)
        html_tools.write_json(self.tool_dir / "project.json", {"workspace_dir": str(workspace)})
        html_tools.add_page(SimpleNamespace(name="home.html", delete_html=False))

        self.assertTrue((workspace / "output" / "pages" / "home.html").is_file())
        self.assertFalse((self.tool_dir / "output" / "pages" / "home.html").exists())
        for filename in ("style-new.css", "rtl-new.css", "page-new.css", "script-new.js", "page-new.js"):
            self.assertTrue((workspace / "output" / filename).is_file())
            self.assertFalse((self.tool_dir / "output" / filename).exists())

    def test_rejects_workspace_outside_managed_root(self):
        outside = self.root / "outside"
        outside.mkdir()
        html_tools.write_json(self.tool_dir / "project.json", {"workspace_dir": str(outside)})
        with self.assertRaises(SystemExit):
            html_tools.workspace_root()

    def test_rejects_symlink_workspace_when_supported(self):
        outside = self.root / "outside"
        outside.mkdir()
        link = self.tool_dir / "workspaces" / "brandx"
        link.parent.mkdir()
        try:
            link.symlink_to(outside, target_is_directory=True)
        except (OSError, NotImplementedError):
            self.skipTest("Directory symlinks are unavailable in this environment.")
        with self.assertRaises(SystemExit):
            html_tools.project_workspace_for("brandx")


if __name__ == "__main__":
    unittest.main()
