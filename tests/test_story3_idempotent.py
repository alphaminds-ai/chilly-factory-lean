import pathlib, shutil, subprocess, unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]
PHP=shutil.which("php") or str(pathlib.Path.home()/"workspace/tools/bin/php")
class Story3(unittest.TestCase):
    def test_replay_returns_original(self):
        code="require 'wp-content/plugins/example-hello-v2/src/IdempotentOrders.php';"
        code+="$s=new ChillyLean\\IdempotentOrders(); $n=0;"
        code+="$make=function() use (&$n){ $n++; return 'order-'.$n; };"
        code+="$a=$s->create('key-1234',$make); $b=$s->create('key-1234',$make);"
        code+="echo $a->value()==='order-1'&&$b->value()==='order-1'&&$n===1?'ok':'bad';"
        code+="$c=$s->create('bad key!',$make); echo !$c->isOk()?'reject':'bad';"
        r=subprocess.run([PHP,"-r",code],capture_output=True,text=True,cwd=ROOT)
        self.assertEqual(r.stdout,"okreject",r.stderr)
    def test_unique_key_sql(self):
        src=(ROOT/"wp-content/plugins/example-hello-v2/src/IdempotentOrders.php").read_text()
        self.assertIn("UNIQUE KEY idempotency_key",src)
if __name__=="__main__": unittest.main()
