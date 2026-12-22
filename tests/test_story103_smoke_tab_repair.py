"""Story 103: smoke tab repair (DEF-064).

Deploy 51042804644 smoke failed "active tab bg" empty after
Story 101 declutter removed the home tabs. Smoke and the
visual gate now mirror the current home: zero home tabs and
the hero search button background at the same exact ink
colour rgb(16, 20, 24) the active tab clause required.
"""
import json, pathlib, shutil, subprocess, sys, unittest
R = pathlib.Path(__file__).resolve().parents[1]
SMOKE = (R / "scripts/staging_smoke.mjs").read_text()
GATE = (R / "scripts/factory/visual_gate.py").read_text()
BASE = json.loads((R / "design/visual-baseline.json").read_text())
STORY = (R / "stories/STORY-103-smoke-tab-repair.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story103(unittest.TestCase):
    def test_zero_home_tabs_mirror_kept(self):
        self.assertIn("DEF-064", STORY)
        self.assertIn("51042804644", STORY)
        # The stale active-tab read is gone from smoke and gate.
        self.assertNotIn(".chilly-tabs .is-active", SMOKE)
        self.assertNotIn("active tab bg", SMOKE)
        self.assertNotIn("tabBg", SMOKE)
        self.assertNotIn("tabBg", GATE)
        for needle in (
                'tabs: document.querySelectorAll(".chilly-tabs").length',
                "mirror.tabs !== 0",
                "tabs=${mirror.tabs}",
                "mirror.popularCount < 1",
                "mirror.popularCount > 8",
                "mirror.planGrid !== 0",
                "!mirror.footerLast",
                "Show all destinations",
                "Mirror smoke"):
            self.assertIn(needle, SMOKE)
    def test_search_button_bg_exact_ink(self):
        # Same exact colour, on the element the mirror home
        # renders; empty or unknown still fails closed.
        for needle in (
                'searchBtn = g(".chilly-search-btn")',
                "searchBtnBg: searchBtn?.backgroundColor",
                'cs.searchBtnBg !== "rgb(16, 20, 24)"',
                "search button bg ${cs.searchBtnBg}"):
            self.assertIn(needle, SMOKE)
    def test_visual_baseline_v2_search_btn(self):
        self.assertEqual(BASE["version"], 3)  # Story 108 DEF-069
        self.assertEqual(BASE["common"]["searchBtnBg"],
                         "rgb(16, 20, 24)")
        self.assertNotIn("tabBg", BASE["common"])
        self.assertEqual(BASE["common"]["minWrapRadius"], 28)
        self.assertEqual(BASE["common"]["minCardRadius"], 20)
        self.assertIn('got.get("searchBtnBg")', GATE)
        sys.path.insert(0, str(R / "scripts/factory"))
        import visual_gate
        good = {"bodyBg": "rgb(241, 245, 249)",
                "cardBg": "rgb(255, 255, 255)", "cardRadius": 28,
                "wrapRadius": 999,
                "searchBtnBg": "rgb(16, 20, 24)",
                "toggle": True, "theme": "light",
                "heroBg": "url(hero.svg)"}
        full = {v: dict(good, **w)
                for v, w in BASE["views"].items()}
        self.assertEqual(visual_gate.compare(BASE, full), [])
        empty = {v: dict(x, searchBtnBg="")
                 for v, x in full.items()}
        self.assertTrue(visual_gate.compare(BASE, empty))
        self.assertTrue(visual_gate.compare(BASE, {}))
        story9 = (R / "tests/test_story9_visual_gate.py").read_text()
        self.assertIn("searchBtnBg", story9)
        self.assertNotIn("tabBg", story9)
    def test_other_smoke_clauses_kept(self):
        # Catalogue, search, theme and overflow not weakened.
        for needle in (
                "SMOKE_DEADLINE_MS = 7 * 60_000",
                'catalogue.state !== "complete"',
                "Number(catalogue.destinations) < 200",
                "Number(catalogue.published) !== Number(catalogue.total)",
                "destNames.length < 50",
                "cs.wrapRadius < 28",
                "cs.cardRadius < 20",
                "hero\\.svg",
                "theme toggle missing",
                "toggle not persisted",
                "horizontal overflow",
                "catalogue overflow",
                "noindex missing",
                "console/page errors",
                "Dashboard data protected",
                'data-factory-dashboard-page="ready"'):
            self.assertIn(needle, SMOKE)
        node = shutil.which("node")
        if node:
            out = subprocess.run(
                [node, "--check", "scripts/staging_smoke.mjs"],
                cwd=R, capture_output=True, text=True)
            self.assertEqual(out.returncode, 0, out.stderr)
        self.assertIn("Story ask: does Story 103", STORY)
        acdsp = STORY[STORY.index("## Ask Check Decide Save Pick"):]
        self.assertNotRegex(acdsp, r"<[a-z/][^>]*>")
        self.assertIn("first-pass checklist from story 93",
                      STORY.lower())
    def test_def064_recorded(self):
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-064")
        self.assertEqual(ids[i - 1], "DEF-063")
        entry = DEFECTS["defects"][i]
        self.assertIn("51042804644", entry["name"])
        self.assertIn("active tab bg", entry["name"])
        self.assertEqual(
            entry["test"],
            "tests/test_story103_smoke_tab_repair.py")
        self.assertIn("tabs=0", entry["marker"])
        self.assertIn("searchBtnBg", entry["marker"])
if __name__ == "__main__":
    unittest.main()
