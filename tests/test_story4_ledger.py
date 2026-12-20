import pathlib, shutil, subprocess, unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]
PHP=shutil.which("php") or str(pathlib.Path.home()/"workspace/tools/bin/php")
class Story4(unittest.TestCase):
    def test_append_only_reconcile(self):
        code="require 'wp-content/plugins/example-hello-v2/src/Ledger.php';"
        code+="$l=new ChillyLean\\Ledger(); $l->append(1000,'topup'); $l->append(-400,'debit');"
        code+="echo $l->balance()===600&&$l->count()===2?'ok':'bad';"
        code+="$l->append(400,'correction'); echo $l->balance()===1000&&$l->count()===3?'corr':'bad';"
        code+="echo method_exists($l,'update')||method_exists($l,'delete')?'bad':'immutable';"
        code+="$r=$l->append(0,'zero'); echo !$r->isOk()?'reject':'bad';"
        r=subprocess.run([PHP,"-r",code],capture_output=True,text=True,cwd=ROOT)
        self.assertEqual(r.stdout,"okcorrimmutablereject",r.stderr)
if __name__=="__main__": unittest.main()
