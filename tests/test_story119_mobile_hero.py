"""Story 119: vanilla mobile hero fits smoke limit (DEF-078)."""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
class Story119(unittest.TestCase):
    def test_mobile_hero_padding_and_defect(self):
        css = (R / "wp-content/themes/chilly-vanilla/assets/components.css").read_text()
        mobile = css.split("@media (max-width: 640px)")[1]
        self.assertIn(".chilly-hero { padding: 14px 16px; }", mobile)
        self.assertIn(".chilly-hero-card { padding: 20px; }", mobile)
        smoke = (R / "scripts/staging_smoke.mjs").read_text()
        self.assertIn("heroH > 560", smoke)
        defects = json.loads((R / "policy/defects.json").read_text())["defects"]
        ids = [d["id"] for d in defects]
        self.assertEqual(ids[ids.index("DEF-078") - 1], "DEF-077")
        by_id = {d["id"]: d for d in defects}
        self.assertEqual(by_id["DEF-078"]["test"], "tests/test_story119_mobile_hero.py")
if __name__ == "__main__":
    unittest.main()
