"""Story 107: destination card contrast/alignment (DEF-068)."""
import json,pathlib,shutil,subprocess,unittest
R=pathlib.Path(__file__).resolve().parents[1]
CSS=(R/"wp-content/themes/chilly-lean/style.css").read_text()
FN=(R/"wp-content/themes/chilly-lean/functions.php").read_text()
QA=(R/"qa-uiux/run.mjs").read_text()
STORY=(R/"stories/STORY-107-dest-card-contrast.md").read_text()
DEFECTS=json.loads((R/"policy/defects.json").read_text())
class Story107(unittest.TestCase):
    def test_card_grid_alignment(self):
        self.assertIn("grid-template-columns:auto minmax(0,1fr) auto",CSS)
        self.assertIn(".chilly-dest-main{display:grid",CSS)
        self.assertIn("chilly-dest-main",FN)
        self.assertIn("-webkit-line-clamp:2",CSS)
    def test_surface_contrast_light_dark(self):
        self.assertIn("--chilly-paper:#F1F5F9",CSS)
        self.assertIn("--chilly-line:#B9C6D6",CSS)
        self.assertIn("--chilly-card:#1C2531",CSS)
        self.assertIn("box-shadow:var(--elevation-card)",CSS)
        self.assertIn("Version: 2.9.4",CSS)
    def test_qa_and_defect_recorded(self):
        self.assertIn('rec("dest-cards-107"',QA); self.assertIn("DEF-068",STORY)
        ids=[d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(ids,sorted(ids))
        i=ids.index("DEF-068"); self.assertEqual(ids[i-1],"DEF-067")
        self.assertIn("dest-cards-107",DEFECTS["defects"][i]["marker"])
    def test_flag_name_matching_executed(self):
        php=shutil.which("php")
        if not php: self.skipTest("php missing")
        code=r"""
define("ABSPATH","/tmp/");
function add_action(...$a){} function add_shortcode(...$a){} function add_filter(...$a){}
function __($s,$d=null){return $s;} function esc_html__($s,$d=null){return $s;}
function esc_attr__($s,$d=null){return $s;} function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES);}
function esc_url($s){return $s;} function home_url($p="/"){return $p;}
class FakeCountries{function get_countries(){return ["BN"=>"Brunei","CN"=>"China","CI"=>"Côte d’Ivoire","CW"=>"Curaçao","CD"=>"Congo (the Democratic Republic of the)","CG"=>"Congo (the Republic of the)","TR"=>"Türkiye","HK"=>"Hong Kong","AX"=>"Åland Islands","BQ"=>"Bonaire, Sint Eustatius and Saba","VA"=>"Vatican City State","VG"=>"Virgin Islands (British)","VI"=>"Virgin Islands (U.S.)","KP"=>"Korea (the Democratic People's Republic of)","KR"=>"Korea (the Republic of)","MF"=>"Saint Martin (French part)"];}}
class FakeWC{public $countries;function __construct(){$this->countries=new FakeCountries();}}
function WC(){static $w=null;if(!$w)$w=new FakeWC();return $w;}
require "wp-content/themes/chilly-lean/functions.php";
$cases=["Brunei Darussalam"=>"BN","China mainland"=>"CN","Cote d'Ivoire"=>"CI","Curaçao"=>"CW","Democratic Republic of the Congo"=>"CD","Republic of the Congo"=>"CG","Turkey"=>"TR","Hong Kong (China)"=>"HK","Aland Islands"=>"AX","Bonaire"=>"BQ","Vatican City"=>"VA","Virgin Islands- British"=>"VG","Virgin Islands- US"=>"VI","North Korea"=>"KP","South Korea"=>"KR","French Saint Martin"=>"MF","Europe"=>""];
foreach($cases as $n=>$c){assert(chilly_lean_country_code($n)===$c,$n." expected ".$c);}
echo "flag matching OK";
"""
        out=subprocess.run([php,"-d","zend.assertions=1","-d","assert.exception=1","-r",code],cwd=R,capture_output=True,text=True)
        self.assertEqual(out.returncode,0,out.stderr+out.stdout)
        self.assertIn("flag matching OK",out.stdout)
if __name__=="__main__": unittest.main()
