import pathlib, shutil, subprocess, unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]
PHP=shutil.which("php") or str(pathlib.Path.home()/"workspace/tools/bin/php")
def php(code):
    r=subprocess.run([PHP,"-r",code],capture_output=True,text=True,cwd=ROOT)
    return r
class Story1(unittest.TestCase):
    def test_tokens_validated_and_css(self):
        css=(ROOT/"wp-content/plugins/example-hello-v2/assets/tokens.css").read_text()
        for v in ["--chilly-bg","--chilly-fg","--chilly-accent","prefers-color-scheme: dark","max-width:100%"]:
            self.assertIn(v,css)
        code="require 'wp-content/plugins/example-hello-v2/src/DesignTokens.php';"
        code+="$t=ChillyLean\\DesignTokens::fromHex('#0af','#fff'); echo $t->isOk()?'ok':'bad';"
        code+="$b=ChillyLean\\DesignTokens::fromHex('red;evil','#fff'); echo $b->isOk()?'bad':'reject';"
        r=php(code); self.assertEqual(r.stdout,"okreject",r.stderr)
if __name__=="__main__": unittest.main()
