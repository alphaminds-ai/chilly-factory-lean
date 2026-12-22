"""Story 112 presentation reset."""
import pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
CSS=(R/"wp-content/themes/chilly-lean/style.css").read_text()
TJ=(R/"wp-content/themes/chilly-lean/theme.json").read_text()
class S112(unittest.TestCase):
 def test_primitives(self):
  self.assertIn("Story 112 presentation reset",CSS)
  self.assertIn("Version: 2.9.3",CSS)
  self.assertIn('"slug": "surface"',TJ)
  self.assertIn(".chilly-data-toggle-btn[aria-pressed=\"true\"]",CSS)
  self.assertIn("@media(min-width:1025px){.chilly-dest-list",CSS)
if __name__=="__main__": unittest.main()
