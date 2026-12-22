"""Story 110: India plan cards + visual gate (DEF-071)."""
import importlib.util,json,pathlib,unittest
R=pathlib.Path(__file__).resolve().parents[1]
CSS=(R/"wp-content/themes/chilly-lean/style.css").read_text()
PLUGIN=(R/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA=(R/"qa-uiux/run.mjs").read_text()
POLICY=json.loads((R/"policy/visual-gate.json").read_text())
DEFECTS=json.loads((R/"policy/defects.json").read_text())
spec=importlib.util.spec_from_file_location("acdsp",R/"scripts/factory/acdsp_visual_gate.py")
gate=importlib.util.module_from_spec(spec); spec.loader.exec_module(gate)
class Story110(unittest.TestCase):
    def test_plan_card_grid(self):
        self.assertIn(".chilly-plan-row{background:var(--bg-surface);color:var(--fg-primary);display:grid;grid-template-columns:auto minmax(0,1fr) auto",CSS)
        self.assertIn(".chilly-plan-price-wrap{align-self:start",CSS)
    def test_debug_and_duplicates_gone(self):
        self.assertIn('class="v2-hello" data-v2-hello="1" hidden',PLUGIN)
        self.assertIn(".wc-block-mini-cart{display:none",CSS)
    def test_qa_clause(self):
        self.assertIn('rec("plan-cards-110"',QA)
        self.assertIn("DEF-071",(R/"stories/STORY-110-india-visual-gate.md").read_text())
        ids=[d["id"] for d in DEFECTS["defects"]]
        i=ids.index("DEF-071"); self.assertEqual(ids[i-1],"DEF-070")
    def test_visual_gate_blocks_bad_fixture(self):
        self.assertEqual(gate.check(R,POLICY),[])
        bad=dict(POLICY); bad["qa_clauses"]=["missing-clause-xyz"]
        self.assertTrue(gate.check(R,bad))
        bad2=dict(POLICY); bad2["screenshot_artifact"]=False
        self.assertTrue(gate.check(R,bad2))
    def test_semantic_tokens_and_tablet(self):
        for tok in ("--bg-canvas","--bg-surface","--border-default","--fg-primary","--accent-primary","--radius-ui-card","--elevation-card"):
            self.assertIn(tok,CSS)
        self.assertIn("tablet-light",QA); self.assertIn("tablet-dark",QA)
        self.assertIn("misc110.cartLinks === 1",QA)
        self.assertIn("footerDup",QA); self.assertIn("floatOverlap",QA)
        gate_src=(R/"scripts/factory/acdsp_visual_gate.py").read_text()
        self.assertIn("hardcoded colour outside tokens",gate_src)
        self.assertIn("semantic token unused",gate_src)
        smoke=(R/"scripts/staging_smoke.mjs").read_text()
        self.assertIn("hello marker missing or visible",smoke)
        for bad in (".x{color:#FF0000}",".x{color:rgba(255,0,0,1)}",
                    ".x{COLOR:#FF0000}",".x{color:RGB(255,0,0)}",
                    ".x{color:hsla(0,100%,50%,1)}"):
            self.assertTrue(gate.colour_errors(bad),bad)
        self.assertEqual(gate.colour_errors(":root{--x:#FF0000}.x{color:var(--x)}"),[])
if __name__=="__main__": unittest.main()
