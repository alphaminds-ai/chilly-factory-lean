import pathlib, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
class Story17(unittest.TestCase):
    def test_contract_and_gate(self):
        story = (ROOT/"stories/STORY-17-uiux-functional-gate.md").read_text()
        for k in ["catalogue state complete","Forbidden","dry-run","never PASS"]:
            self.assertIn(k.lower(), story.lower())
        run = (ROOT/"qa-uiux/run.mjs").read_text()
        for clause in ["catalogue-complete","search-japan","destination-page",
                       "product-page","${label}-render","/my-account/",
                       "toggle-flip-persist","console-errors"]:
            self.assertIn(clause, run)
        self.assertIn("test2.blackbyte.net", run)
        self.assertNotIn("add-to-cart&quantity", run)
        wf = (ROOT/".github/workflows/qa-uiux.yml").read_text()
        self.assertIn("workflow_dispatch", wf)
        self.assertIn("upload-artifact", wf)
        self.assertIn("persist-credentials: false", wf)
if __name__ == "__main__":
    unittest.main()
