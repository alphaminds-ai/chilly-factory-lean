import pathlib, shutil, subprocess, unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
SRC_PATH = ROOT / "wp-content/plugins/example-hello-v2/src/SupplierFixtures.php"
SRC = SRC_PATH.read_text() if SRC_PATH.exists() else ""
STORY_PATH = ROOT / "stories/STORY-159-supplier-fixtures.md"
STORY = STORY_PATH.read_text() if STORY_PATH.exists() else ""
PHP = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")


def php(code):
    return subprocess.run([PHP, "-r", code], capture_output=True, text=True, cwd=ROOT)


# Synthetic markers are short dummy values, never real secrets or costs.
ESIM_ROW = (
    "['packageCode'=>'SYN-AE-1','slug'=>'syn-ae-1','name'=>'Synthetic AE 1GB',"
    "'locationCode'=>'ae','locationName'=>'Synthetic Emirates',"
    "'volume'=>1073741824,'duration'=>7,'durationUnit'=>'DAY',"
    "'retailPrice'=>123400,'currencyCode'=>'usd']"
)
MB_ROW = (
    "['sku'=>'SYN-MB-1','name'=>'Synthetic MB 2GB','destination'=>'in',"
    "'destination_name'=>'Synthetic India','data_mb'=>2048,"
    "'validity_days'=>30,'price_cents'=>999,'currency'=>'USD']"
)


class T(unittest.TestCase):
    def test_success_empty_destination_and_integer_minor_price(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/SupplierFixtures.php';"
            "use ChillyLean\\SupplierFixtures as F;"
            f"$r=F::parseEsimAccess([{ESIM_ROW}]);"
            "echo ('ok'===$r['status'] && 1===count($r['plans']) && 0===$r['quarantined'])?'esim;':'bad;';"
            "$p=$r['plans'][0];"
            "echo ('AE'===$p['destination_code'] && 'Synthetic Emirates'===$p['destination_name'])?'dest;':'bad;';"
            "echo (1234===$p['price_cents'] && is_int($p['price_cents']) && 'USD'===$p['currency'])?'cents;':'bad;';"
            "echo (1024===$p['data_mb'] && 7===$p['validity_days'])?'data;':'bad;';"
            f"$m=F::parseMultibyteSynthetic([{MB_ROW}]);"
            "$q=$m['plans'][0];"
            "echo ('ok'===$m['status'] && 'multibyte-synthetic'===$q['supplier'])?'mb;':'bad;';"
            "echo ('IN'===$q['destination_code'] && 999===$q['price_cents'] && 2048===$q['data_mb'])?'mbmap;':'bad;';"
            "foreach ([F::parseEsimAccess([]),F::parseMultibyteSynthetic([])] as $e) {"
            "  echo ('ok'===$e['status'] && []===$e['plans'] && 0===$e['quarantined'])?'empty;':'bad;'; }"
            # Destination name falls back to the code, never invented.
            f"$row={ESIM_ROW}; unset($row['locationName']);"
            "$r=F::parseEsimAccess([$row]);"
            "echo ('AE'===$r['plans'][0]['destination_name'])?'destfb;':'bad;';"
        )
        r = php(code)
        self.assertEqual(r.stdout, "esim;dest;cents;data;mb;mbmap;empty;empty;destfb;", r.stderr)

    def test_malformed_timeout_error_and_oversized_payloads_fail_closed(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/SupplierFixtures.php';"
            "use ChillyLean\\SupplierFixtures as F;"
            "$bad=['synthetic',42,null,true,1.5,"
            "  ['error'=>'syn-e1'],['success'=>false],['success'=>'yes'],"
            "  ['timeout'=>true,'error'=>'syn-e2'],['plans'=>[]]];"
            "foreach ($bad as $payload) { $r=F::parseEsimAccess($payload);"
            "  echo ('error'===$r['status'] && []===$r['plans'])?'err;':'bad;';"
            "  echo (false===strpos(json_encode(F::publicView($r)),'syn-e'))?'noecho;':'bad;'; }"
            f"$row={ESIM_ROW};"
            "$r=F::parseEsimAccess(array_fill(0,F::MAX_ROWS+1,$row));"
            "echo ('error'===$r['status'] && []===$r['plans'])?'oversized;':'bad;';"
            "$r=F::parseMultibyteSynthetic(['error'=>'syn-e3']);"
            "echo ('error'===$r['status'])?'mberr;':'bad;';"
        )
        r = php(code)
        self.assertEqual(r.stdout, ("err;noecho;" * 10) + "oversized;mberr;", r.stderr)

    def test_quarantine_matrix_money_destination_and_html(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/SupplierFixtures.php';"
            "use ChillyLean\\SupplierFixtures as F;"
            f"$base={ESIM_ROW}; $variants=[];"
            "$v=$base; unset($v['locationCode']); $variants[]=$v;"
            "$v=$base; $v['locationCode']=''; $variants[]=$v;"
            "$v=$base; $v['locationCode']='A E'; $variants[]=$v;"
            "$v=$base; $v['currencyCode']='EUR'; $variants[]=$v;"
            "$v=$base; $v['currencyCode']='US'; $variants[]=$v;"
            "foreach ([0,-100,'123400',1234.0,12.34,true,false,null,123450,123401] as $money) {"
            "  $v=$base; $v['retailPrice']=$money; $variants[]=$v; }"
            "$v=$base; $v['name']='<script>syn</script>'; $variants[]=$v;"
            "$v=$base; $v['locationName']='<b>Syn</b>'; $variants[]=$v;"
            "$v=$base; $v['name']=str_repeat('a',F::MAX_TEXT+1); $variants[]=$v;"
            "$v=$base; $v['volume']=true; $variants[]=$v;"
            "$v=$base; $v['duration']=7.0; $variants[]=$v;"
            "$v=$base; $v['durationUnit']='HOUR'; $variants[]=$v;"
            "unset($v['packageCode']); $v['durationUnit']='DAY'; $variants[]=$v;"
            "$variants[]='not-a-row'; $variants[]=42; $variants[]=null;"
            "$r=F::parseEsimAccess($variants);"
            "echo ('ok'===$r['status'] && []===$r['plans'])?'none;':'bad;';"
            "echo (count($variants)===$r['quarantined'])?'allq;':'bad;';"
            # One good row beside bad rows: good survives, bad quarantined.
            "$r=F::parseEsimAccess(array_merge([$base],$variants));"
            "echo (1===count($r['plans']) && count($variants)===$r['quarantined'])?'mixed;':'bad;';"
            # Multibyte synthetic: same money and destination rules.
            f"$mb={MB_ROW}; $bad=[];"
            "foreach ([0,-1,'999',9.99,true,null] as $money) {"
            "  $v=$mb; $v['price_cents']=$money; $bad[]=$v; }"
            "$v=$mb; $v['currency']='AED'; $bad[]=$v;"
            "$v=$mb; unset($v['destination']); $bad[]=$v;"
            "$v=$mb; $v['destination']='IND'; $bad[]=$v;"
            "$v=$mb; $v['name']='<img src=x>'; $bad[]=$v;"
            "$r=F::parseMultibyteSynthetic($bad);"
            "echo ([]===$r['plans'] && count($bad)===$r['quarantined'])?'mbq;':'bad;';"
        )
        r = php(code)
        self.assertEqual(r.stdout, "none;allq;mixed;mbq;", r.stderr)

    def test_duplicate_ids_identical_and_conflicting(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/SupplierFixtures.php';"
            "use ChillyLean\\SupplierFixtures as F;"
            f"$a={ESIM_ROW};"
            "$r=F::parseEsimAccess([$a,$a]);"
            "echo (1===count($r['plans']) && 1===$r['quarantined'])?'dup;':'bad;';"
            "$b=$a; $b['retailPrice']=999900;"
            "$r=F::parseEsimAccess([$a,$b]);"
            "echo ([]===$r['plans'] && 2===$r['quarantined'])?'dupprice;':'bad;';"
            "$b=$a; $b['locationCode']='IN';"
            "$r=F::parseEsimAccess([$a,$b]);"
            "echo ([]===$r['plans'] && 2===$r['quarantined'])?'dupdest;':'bad;';"
            f"$m={MB_ROW}; $n=$m; $n['price_cents']=1;"
            "$r=F::parseMultibyteSynthetic([$m,$n]);"
            "echo ([]===$r['plans'] && 2===$r['quarantined'])?'mbdup;':'bad;';"
        )
        r = php(code)
        self.assertEqual(r.stdout, "dup;dupprice;dupdest;mbdup;", r.stderr)

    def test_secret_cost_activation_fields_never_reach_any_view(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/SupplierFixtures.php';"
            "use ChillyLean\\SupplierFixtures as F;"
            f"$row={ESIM_ROW};"
            "$row['secretKey']='syn-a1'; $row['apiKey']='syn-a2';"
            "$row['wholesaleCost']=111; $row['supplier_cost_cents']=222;"
            "$row['rawPrice']=333; $row['activationCode']='syn-a3';"
            "$row['meta']=['cost'=>'syn-a4','credential'=>'syn-a5',"
            "  'nested'=>['activation_secret'=>'syn-a6','unitCost'=>'syn-a7']];"
            "$row['locationNetworkList']=[['operatorList'=>"
            "  [['operatorName'=>'SynNet','secretKey'=>'syn-a8']]]];"
            "$r=F::parseEsimAccess([$row]);"
            "echo (1===count($r['plans']))?'kept;':'bad;';"
            "$views=[json_encode($r),json_encode(F::publicView($r))];"
            "foreach ($views as $json) {"
            "  foreach (['syn-a1','syn-a2','syn-a3','syn-a4','syn-a5','syn-a6','syn-a7','syn-a8',"
            "      'secretKey','apiKey','wholesaleCost','supplier_cost','rawPrice',"
            "      'activationCode','credential','unitCost','SynNet'] as $needle) {"
            "    echo (false===strpos($json,$needle))?'clean;':'LEAK;'; } }"
            "$keys=array_keys(F::publicView($r)['plans'][0]); sort($keys);"
            "echo (['currency','data_mb','destination_code','destination_name','id',"
            "  'name','price_cents','supplier','validity_days']===$keys)?'allowlist;':'bad;';"
            f"$mb={MB_ROW}; $mb['cost_cents']=444; $mb['activation']='syn-b1';"
            "$mb['auth']=['key'=>'syn-b2'];"
            "$r=F::parseMultibyteSynthetic([$mb]);"
            "$json=json_encode(F::publicView($r));"
            "foreach (['syn-b1','syn-b2','cost_cents','activation'] as $needle) {"
            "  echo (false===strpos($json,$needle))?'mbclean;':'LEAK;'; }"
        )
        r = php(code)
        self.assertEqual(
            r.stdout, "kept;" + "clean;" * 34 + "allowlist;" + "mbclean;" * 4, r.stderr
        )

    def test_oversized_destination_case_variant_duplicate_and_quote_breakout(self):
        code = (
            "require 'wp-content/plugins/example-hello-v2/src/SupplierFixtures.php';"
            "use ChillyLean\\SupplierFixtures as F;"
            f"$base={ESIM_ROW}; $variants=[];"
            # Oversized destination code, with and without a name to fall
            # back from: quarantined, never destination_name (repair 1).
            "$v=$base; $v['locationCode']=str_repeat('A',100000); $variants[]=$v;"
            "$v=$base; $v['locationCode']='AE-'.str_repeat('B',100000);"
            "  unset($v['locationName']); $variants[]=$v;"
            "$v=$base; $v['locationCode']=str_repeat('A',F::MAX_DESTINATION_CODE+1);"
            "  $variants[]=$v;"
            "$v=$base; $v['locationName']=str_repeat('a',F::MAX_TEXT+1); $variants[]=$v;"
            # Quote-only attribute-breakout display text (residual).
            "$v=$base; $v['name']='\" onmouseover=\"syn'; $variants[]=$v;"
            "$v=$base; $v['locationName']='x\" onmouseover=\"syn'; $variants[]=$v;"
            "$v=$base; $v['name']='x`onmouseover=syn'; $variants[]=$v;"
            "$r=F::parseEsimAccess($variants);"
            "echo ([]===$r['plans'] && count($variants)===$r['quarantined'])?'esimq;':'bad;';"
            "echo (strlen(json_encode(F::publicView($r)))<1000)?'bounded;':'bad;';"
            # Boundary: a code exactly at the cap still parses.
            "$v=$base; $v['locationCode']=str_repeat('A',F::MAX_DESTINATION_CODE);"
            "  unset($v['locationName']);"
            "$r=F::parseEsimAccess([$v]);"
            "echo (1===count($r['plans'])"
            "  && F::MAX_DESTINATION_CODE===strlen($r['plans'][0]['destination_name']))"
            "  ?'atcap;':'bad;';"
            # Multibyte synthetic: oversized destination fields and
            # quote-breakout names quarantine the same way.
            f"$mb={MB_ROW}; $bad=[];"
            "$v=$mb; $v['destination']=str_repeat('A',100000); $bad[]=$v;"
            "$v=$mb; $v['destination_name']=str_repeat('a',F::MAX_TEXT+1); $bad[]=$v;"
            "$v=$mb; $v['name']='\" onmouseover=\"syn'; $bad[]=$v;"
            "$v=$mb; $v['destination_name']='x\" onmouseover=\"syn'; $bad[]=$v;"
            "$r=F::parseMultibyteSynthetic($bad);"
            "echo ([]===$r['plans'] && count($bad)===$r['quarantined'])?'mbq;':'bad;';"
            # Case-variant duplicate id (repair 2): different price or
            # destination quarantines both; identical apart from case
            # keeps one and quarantines the repeat, for both suppliers.
            "$a=$base; $b=$base; $b['packageCode']='syn-ae-1'; $b['retailPrice']=999900;"
            "$r=F::parseEsimAccess([$a,$b]);"
            "echo ([]===$r['plans'] && 2===$r['quarantined'])?'casedupprice;':'bad;';"
            "$b=$base; $b['packageCode']='SYN-ae-1'; $b['locationCode']='IN';"
            "$r=F::parseEsimAccess([$a,$b]);"
            "echo ([]===$r['plans'] && 2===$r['quarantined'])?'casedupdest;':'bad;';"
            "$b=$base; $b['packageCode']='syn-ae-1';"
            "$r=F::parseEsimAccess([$a,$b]);"
            "echo (1===count($r['plans']) && 1===$r['quarantined'])?'casedupsame;':'bad;';"
            "$m=$mb; $n=$mb; $n['sku']='syn-mb-1'; $n['price_cents']=9999;"
            "$r=F::parseMultibyteSynthetic([$m,$n]);"
            "echo ([]===$r['plans'] && 2===$r['quarantined'])?'mbcasedupprice;':'bad;';"
            "$n=$mb; $n['sku']='syn-mb-1';"
            "$r=F::parseMultibyteSynthetic([$m,$n]);"
            "echo (1===count($r['plans']) && 1===$r['quarantined'])?'mbcasedupsame;':'bad;';"
        )
        r = php(code)
        self.assertEqual(
            r.stdout,
            "esimq;bounded;atcap;mbq;casedupprice;casedupdest;casedupsame;"
            "mbcasedupprice;mbcasedupsame;",
            r.stderr,
        )

    def test_no_live_call_no_float_money_and_story_contract(self):
        self.assertTrue(SRC_PATH.exists())
        for forbidden in [
            "wp_remote", "curl_", "file_get_contents", "fopen(",
            "(float)", "floatval", "round(", "number_format",
            "ESIMACCESS_SECRET", "getenv", "$_REQUEST", "$_GET", "$_POST",
        ]:
            self.assertNotIn(forbidden, SRC)
        self.assertIn("synthetic", SRC.lower())
        self.assertIn("dry-run", SRC.lower())
        self.assertIn("Story 159", STORY)
        self.assertIn("synthetic", STORY.lower())
        self.assertIn("Ask Check Decide Save Pick", STORY)


if __name__ == "__main__":
    unittest.main()
