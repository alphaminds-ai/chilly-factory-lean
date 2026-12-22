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
        self.assertIn(".chilly-plan-row{display:grid;grid-template-columns:auto minmax(0,1fr) auto",CSS)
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
if __name__=="__main__": unittest.main()
