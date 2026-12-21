"""Story 29: pretty slugs + old code redirects. 15 names repeat
across codes, so allocation is deterministic, identity in meta."""
import pathlib, re, shutil, subprocess, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = R / "wp-content/plugins/example-hello-v2"
T = R / "wp-content/themes/chilly-lean"
def php_run(code):
    php = shutil.which("php") or str(pathlib.Path.home() / "workspace/tools/bin/php")
    out = subprocess.run([php, "-d", "zend.assertions=1", "-d", "assert.exception=1",
                          "-r", code], cwd=R, capture_output=True, text=True)
    assert out.returncode == 0, out.stderr + out.stdout
    return out.stdout
class Story29(unittest.TestCase):
    def test_allocation_deterministic_no_duplicates(self):
        out = php_run(r'''
require "wp-content/plugins/example-hello-v2/src/DestinationSlug.php";
use ChillyLean\DestinationSlug;
$terms = [
  ["id"=>1,"code"=>"EU-31","base"=>"austria"],
  ["id"=>2,"code"=>"AT","base"=>"austria"],
  ["id"=>3,"code"=>"EU-33","base"=>"austria"],
  ["id"=>4,"code"=>"AE","base"=>"united-arab-emirates"],
  ["id"=>5,"code"=>"JP","base"=>"japan"],
  ["id"=>6,"code"=>"JPKR-2","base"=>"japan"],
  ["id"=>7,"code"=>"HK","base"=>"hong-kong-china"],
  ["id"=>8,"code"=>"XX-9","base"=>""], // empty name slug: code fallback
];
$a = DestinationSlug::allocate($terms);
assert($a[2] === "austria", "plain code wins clean slug: ".$a[2]);
assert($a[1] === "austria-eu-31" && $a[3] === "austria-eu-33");
assert($a[4] === "united-arab-emirates" && $a[5] === "japan");
assert($a[6] === "japan-jpkr-2" && $a[7] === "hong-kong-china");
assert($a[8] === "xx-9");
assert(count(array_unique($a)) === count($a), "no duplicate slugs");
// Order independence: reversed input, identical allocation.
$b = DestinationSlug::allocate(array_reverse($terms));
ksort($a); ksort($b); assert($a === $b, "sync order must not matter");
echo "allocate OK";
''')
        self.assertIn("allocate OK", out)
        plugin = (P / "example-hello-v2.php").read_text()
        for marker in ["_chilly_location_code", "_chilly_old_slug", "chilly-tmp-",
                       "chilly_destination_slug_migrate", "DestinationSlug::allocate",
                       "sanitize_title"]:
            self.assertIn(marker, plugin)
        upsert = plugin.split("function chilly_catalogue_upsert")[1].split("\nfunction ")[0]
        self.assertIn("chilly_destination_term", upsert)
        self.assertNotIn("strtolower( $pkg->locationCode )", upsert)

    def test_old_slug_redirect_guards(self):
        plugin = (P / "example-hello-v2.php").read_text()
        body = plugin.split("function chilly_destination_old_slug_redirect")[1].split("\nfunction ")[0]
        self.assertIn("is_404()", body)  # never hijack live/cart/checkout
        self.assertIn("REQUEST_METHOD", body)         # GET/HEAD only
        self.assertIn("_chilly_old_slug", body)
        for marker in ["301", "wp_safe_redirect", "get_term_link"]:
            self.assertIn(marker, body)
        self.assertIn("add_action( 'template_redirect', 'chilly_destination_old_slug_redirect'", plugin)

    def test_search_and_list_use_pretty_links(self):
        theme = (T / "functions.php").read_text()
        self.assertIn("get_term_link( $term )", theme)          # list links live
        self.assertIn("'slug'", theme)                          # index carries slug
        self.assertIn("$dest['slug']", theme)                   # keyed by slug, not name
        plugin = (P / "example-hello-v2.php").read_text()
        self.assertIn("delete_transient( 'chilly_destination_index_v1' )", plugin)
        qa = (R / "qa-uiux/run.mjs").read_text()
        self.assertIn("pretty-destination-slugs", qa)

    def test_no_hardcoded_countries(self):
        src = (P / "src/DestinationSlug.php").read_text()
        plugin = (P / "example-hello-v2.php").read_text()
        body = plugin.split("function chilly_destination_term")[1].split(
            "function chilly_catalogue_upsert")[0]
        for text in (src, body):
            self.assertNotRegex(text, re.compile(r"japan|austria|emirates|india|hong-kong", re.I))
if __name__ == "__main__":
    unittest.main()
