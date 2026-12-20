import pathlib, shutil, subprocess, unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]
PHP=shutil.which("php") or str(pathlib.Path.home()/"workspace/tools/bin/php")
class Story5(unittest.TestCase):
    def test_query_validated(self):
        code="require 'wp-content/plugins/example-hello-v2/src/DestinationSearch.php';"
        code+="$q=ChillyLean\\DestinationQuery::fromString('  United Arab Emirates ');"
        code+="echo $q->isOk()&&$q->value()->term==='United Arab Emirates'?'ok':'bad';"
        code+="$b=ChillyLean\\DestinationQuery::fromString('<script>'); echo !$b->isOk()?'reject':'bad';"
        code+="$e=ChillyLean\\DestinationQuery::fromString('   '); echo !$e->isOk()?'empty':'bad';"
        r=subprocess.run([PHP,"-r",code],capture_output=True,text=True,cwd=ROOT)
        self.assertEqual(r.stdout,"okrejectempty",r.stderr)
    def test_ui_tokens_escaped(self):
        src=(ROOT/"wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
        self.assertIn("chilly_search",src); self.assertIn("esc_attr",src); self.assertIn("chilly-card",src)
if __name__=="__main__": unittest.main()
