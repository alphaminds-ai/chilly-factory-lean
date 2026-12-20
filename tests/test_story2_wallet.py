import pathlib, shutil, subprocess, unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]
PHP=shutil.which("php") or str(pathlib.Path.home()/"workspace/tools/bin/php")
class Story2(unittest.TestCase):
    def test_atomic_debit(self):
        code="require 'wp-content/plugins/example-hello-v2/src/Wallet.php';"
        code+="$w=new ChillyLean\\Wallet(1000);"
        code+="$r=$w->debit(ChillyLean\\MoneyCents::of(400)->value()); echo $r->isOk()&&$w->balance()===600?'ok':'bad';"
        code+="$r2=$w->debit(ChillyLean\\MoneyCents::of(700)->value()); echo !$r2->isOk()&&$w->balance()===600?'reject':'bad';"
        code+="$r3=ChillyLean\\MoneyCents::of(-5); echo !$r3->isOk()?'neg':'bad';"
        code+="$r4=ChillyLean\\MoneyCents::of(0); echo !$r4->isOk()?'zero':'bad';"
        r=subprocess.run([PHP,"-r",code],capture_output=True,text=True,cwd=ROOT)
        self.assertEqual(r.stdout,"okrejectnegzero",r.stderr)
    def test_sql_conditional(self):
        src=(ROOT/"wp-content/plugins/example-hello-v2/src/Wallet.php").read_text()
        self.assertIn("balance_cents >= %d",src)  # conditional UPDATE guard for WP repo
if __name__=="__main__": unittest.main()
