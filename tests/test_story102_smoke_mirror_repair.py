"""Story 102: smoke mirror repair (DEF-063).

Deploy 51040782852 smoke failed "destination list 8" after
Story 101 capped home popular destinations at eight and moved
the full list to /destinations/. Smoke now mirrors Story 101:
home popular 1-8 unique plus Show all, footer last, no home
plan grid, and /destinations/ fetched at 50 or more unique.
"""
import json, pathlib, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
SMOKE = (R / "scripts/staging_smoke.mjs").read_text()
STORY = (R / "stories/STORY-102-smoke-mirror-repair.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
class Story102(unittest.TestCase):
    def test_home_popular_1_to_8_unique_show_all(self):
        self.assertIn("DEF-063", STORY)
        self.assertIn("51040782852", STORY)
        # The stale pre-101 home assertions are gone.
        self.assertNotIn("if (destCount < 50)", SMOKE)
        self.assertNotIn("planCount < 3", SMOKE)
        for needle in (
                "[data-popular-destinations] .chilly-dest-list li",
                "li.dataset.destName",
                "mirror.popularCount < 1",
                "mirror.popularCount > 8",
                "new Set(names).size === names.length",
                "names.every(Boolean)",
                ".chilly-show-all",
                r"/\/destinations\/$/.test(mirror.showAllHref)",
                "Show all destinations",
                "Mirror smoke"):
            self.assertIn(needle, SMOKE)
    def test_destinations_fetch_50_unique(self):
        for needle in (
                'new URL("/destinations/", target)',
                'data-all-destinations="live"',
                "destNames.length < 50",
                "destUnique !== destNames.length",
                "destStatus !== 200",
                "Destinations smoke",
                "checkDeadline(\"destinations fetch\")",
                "Smoke transient destinations fetch"):
            self.assertIn(needle, SMOKE)
        # Names come from the rendered rows, never a hardcoded
        # destination list in the smoke script.
        self.assertIn(r'data-dest-name="([^"]+)"', SMOKE)
    def test_footer_last_no_home_plan_grid(self):
        for needle in (
                'document.querySelector("footer .chilly-footer, footer")',
                "afterFooterProductLinks",
                "footerLast: !!footer && afterFooterProductLinks === 0",
                "mirror.planGrid !== 0",
                '".chilly-plan-grid li"',
                "!mirror.footerLast"):
            self.assertIn(needle, SMOKE)
    def test_other_smoke_clauses_kept(self):
        # Nothing else was weakened to turn the deploy green.
        for needle in (
                "SMOKE_DEADLINE_MS = 7 * 60_000",
                "catalogue.state !== \"complete\"",
                "Number(catalogue.destinations) < 200",
                "noindex missing",
                "console/page errors",
                "Dashboard data protected",
                "data-factory-dashboard-page=\"ready\"",
                "toggle not persisted",
                "horizontal overflow"):
            self.assertIn(needle, SMOKE)
        node = shutil.which("node")
        if node:
            out = subprocess.run(
                [node, "--check", "scripts/staging_smoke.mjs"],
                cwd=R, capture_output=True, text=True)
            self.assertEqual(out.returncode, 0, out.stderr)
        self.assertIn("Story ask: does Story 102", STORY)
        acdsp = STORY[STORY.index("## Ask Check Decide Save Pick"):]
        self.assertNotRegex(acdsp, r"<[a-z/][^>]*>")
        self.assertIn("first-pass checklist from story 93",
                      STORY.lower())
    def test_def063_recorded(self):
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids, sorted(ids))
        i = ids.index("DEF-063")
        self.assertEqual(ids[i - 1], "DEF-062")
        entry = DEFECTS["defects"][i]
        self.assertIn("51040782852", entry["name"])
        self.assertIn("destination list 8", entry["name"])
        self.assertEqual(
            entry["test"],
            "tests/test_story102_smoke_mirror_repair.py")
        self.assertIn("popular", entry["marker"])
        self.assertIn("footerLast", entry["marker"])
if __name__ == "__main__":
    unittest.main()
