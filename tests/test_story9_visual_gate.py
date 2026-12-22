import json, pathlib, sys, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts/factory"))
class T(unittest.TestCase):
    def test_baseline_and_gate(self):
        base = json.loads((ROOT/"design/visual-baseline.json").read_text())
        self.assertEqual(base["version"], 2)  # Story 103 DEF-064 baseline v2
        import visual_gate
        good = {"desktop-light": {"bodyBg":"rgb(255, 255, 255)","cardBg":"rgb(255, 255, 255)","cardRadius":28,"wrapRadius":999,"searchBtnBg":"rgb(16, 20, 24)","toggle":True,"theme":"light","heroBg":"url(hero.svg)"}}
        full={v:dict(good["desktop-light"], **w) for v,w in base["views"].items()}
        self.assertEqual(visual_gate.compare(base, full), [])
        bad = {"desktop-light": dict(good["desktop-light"], cardBg="rgb(0, 0, 0)")}
        self.assertTrue(visual_gate.compare(base, bad))
        self.assertTrue(visual_gate.compare(base, {}))  # unknown never PASS
    def test_ci_guards_baseline(self):
        ci = (ROOT/".github/workflows/ci.yml").read_text()
        self.assertIn("visual-baseline", ci)
        smoke = (ROOT/"scripts/staging_smoke.mjs").read_text()
        self.assertIn("computed-styles.json", smoke)
if __name__ == "__main__": unittest.main()
