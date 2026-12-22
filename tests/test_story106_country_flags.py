"""Story 106: country flags (DEF-067)."""
import json, pathlib, shutil, subprocess, unittest
R=pathlib.Path(__file__).resolve().parents[1]
FN=(R/"wp-content/themes/chilly-lean/functions.php").read_text()
JS=(R/"wp-content/themes/chilly-lean/assets/search-header.js").read_text()
CSS=(R/"wp-content/themes/chilly-lean/style.css").read_text()
QA=(R/"qa-uiux/run.mjs").read_text()
STORY=(R/"stories/STORY-106-country-flags.md").read_text()
DEFECTS=json.loads((R/"policy/defects.json").read_text())
SEG=FN[FN.index("function chilly_lean_country_code"):FN.index("function chilly_lean_destinations")]
class Story106(unittest.TestCase):
    def test_code_derived_from_woocommerce(self):
        self.assertIn("get_countries()",SEG)
        self.assertIn("$norm",SEG)  # Story 107 normalised matching
        self.assertIn("'code'",FN); self.assertIn("'flag'",FN)
        self.assertIn("chilly_destination_index_v2",FN)
    def test_flags_on_cards_search_destination(self):
        self.assertIn("chilly_lean_flag_html( $entry['name'], $entry['slug'] )",FN)
        self.assertIn("chilly_lean_flag_html( $term->name, $term->slug )",FN)
        self.assertIn("chilly-flag",JS); self.assertIn("d.flag",JS); self.assertIn("d.code",JS)
        self.assertIn('role="img"',SEG); self.assertIn("Flag of",SEG)
        self.assertIn(".chilly-flag{",CSS); self.assertIn("Version: 2.8.0",CSS)
    def test_unknown_fallback_honest(self):
        self.assertIn("no country flag",SEG)
        self.assertNotIn("http://",SEG); self.assertNotIn("https://",SEG)
        self.assertNotIn("<img",SEG)
    def test_qa_and_defect_recorded(self):
        self.assertIn('rec("flags-106"',QA); self.assertIn("DEF-067",STORY)
        ids=[d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids,sorted(ids))
        i=ids.index("DEF-067"); self.assertEqual(ids[i-1],"DEF-066")
        self.assertIn("flags-106",DEFECTS["defects"][i]["marker"])
if __name__=="__main__": unittest.main()

class Story106Executed(unittest.TestCase):
    def test_parenthetical_and_unknown_executed(self):
        php=shutil.which("php")
        if not php: self.skipTest("php missing")
        code=r"""
define("ABSPATH","/tmp/");
function add_action(...$a) {} function add_shortcode(...$a) {} function add_filter(...$a) {}
function __($s,$d=null){return $s;} function esc_html__($s,$d=null){return $s;}
function esc_attr__($s,$d=null){return $s;} function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_url($s){return $s;} function home_url($p="/"){return $p;}
class FakeCountries{function get_countries(){return ["US"=>"United States (US)","GB"=>"United Kingdom (UK)","JP"=>"Japan"];}}
class FakeWC{public $countries;function __construct(){$this->countries=new FakeCountries();}}
function WC(){static $w=null;if(!$w)$w=new FakeWC();return $w;}
require "wp-content/themes/chilly-lean/functions.php";
assert(chilly_lean_country_code("United States","united-states")==="US","US parenthetical");
assert(chilly_lean_country_code("United Kingdom","united-kingdom")==="GB","GB parenthetical");
assert(chilly_lean_country_code("Japan","japan")==="JP","JP plain");
assert(chilly_lean_country_code("Europe","europe")==="","regional unknown");
assert(str_contains(chilly_lean_flag_html("Europe","europe"),"no country flag"),"globe label");
assert(str_contains(chilly_lean_flag_html("United States","united-states"),'data-country-code="US"'),"US flag");
echo "flags executed OK";
"""
        out=subprocess.run([php,"-d","zend.assertions=1","-d","assert.exception=1","-r",code],cwd=R,capture_output=True,text=True)
        self.assertEqual(out.returncode,0,out.stderr+out.stdout)
        self.assertIn("flags executed OK",out.stdout)
