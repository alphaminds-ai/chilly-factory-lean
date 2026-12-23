"""Story 53 regression: search dropdown least price, language/currency,
mobile Get eSIM alignment. Escape was QA asserting only input exists."""
import pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
T = R / "wp-content/themes/chilly-lean"
class Story53(unittest.TestCase):
    def test_search_dropdown_least_price_live(self):
        php = (T/"functions.php").read_text(); js = (T/"assets/search-header.js").read_text()
        self.assertIn("chilly_lean_destination_index", php)
        self.assertIn("MIN(CAST(pm.meta_value", php)  # least published price
        self.assertIn("post_status = 'publish'", php)
        self.assertIn("chilly_destination_search", php)
        self.assertIn("minPriceUsd", js); self.assertIn("listbox", php)
        # Search-render fix: wp:shortcode block did not render on test2
        # (.chilly-search-input absent, QA 50783541518); patterns must echo
        # the form via wp:html like destinations.php. Shortcode registration
        # stays for 404/template use.
        self.assertIn("add_shortcode", php)
        self.assertIn("[chilly_destination_search]", (T/"templates/404.html").read_text())
        for f in ["patterns/hero-search.php","patterns/why-cta.php"]:
            body = (T/f).read_text()
            self.assertIn("<!-- wp:html --><?php echo function_exists('chilly_lean_search_form') ? chilly_lean_search_form() : ''; ?><!-- /wp:html -->", body)
            self.assertNotIn("wp:shortcode", body)
            self.assertNotIn("[chilly_destination_search]", body)
            self.assertNotIn("wp:search", body)
    def test_language_currency_header(self):
        h = (T/"parts/header.html").read_text(); js = (T/"assets/search-header.js").read_text()
        self.assertIn("chilly-language-select", h); self.assertIn("chilly-currency-select", h)
        self.assertIn("chilly-currency", js); self.assertIn("chilly-language", js)
        self.assertIn("data-chilly-price-usd", (T/"functions.php").read_text())
    def test_mobile_get_esim_alignment_css(self):
        css = (T/"style.css").read_text(); h = (T/"parts/header.html").read_text()
        self.assertIn("chilly-get-esim", h); self.assertIn(".chilly-get-esim{white-space:nowrap", css)
        self.assertIn("@media (max-width:640px)", css)
        self.assertIn(".chilly-header-controls{order:6", css)
    def test_asset_version_filemtime_cache_bust(self):
        # DEF-009: static theme Version served stale style.css after
        # deploy (pill radius 0 in smoke). Version must derive from
        # filemtime of style.css + scripts, theme Version only fallback.
        php = (T/"functions.php").read_text(); css = (T/"style.css").read_text()
        self.assertIn("function chilly_lean_asset_version(): string", php)
        self.assertIn("filemtime( $path )", php)
        self.assertIn("get_theme_file_path( $relative )", php)
        for asset in ["'style.css'", "'assets/theme-toggle.js'", "'assets/chatbot.js'",
                      "'assets/search-header.js'", "'assets/destination.js'"]:
            self.assertIn(asset, php)
        self.assertIn("$version = chilly_lean_asset_version();", php)
        self.assertNotIn("$version = (string) wp_get_theme()->get( 'Version' );", php)
        self.assertIn("wp_get_theme()->get( 'Version' )", php)  # fallback kept
        self.assertIn(".chilly-search-pill{display:flex", css)
        self.assertIn("border-radius:999px", css)
    def test_qa_types_and_asserts(self):
        qa = (R/"qa-uiux/run.mjs").read_text()
        for marker in ["search-dropdown-least-price","currency-switch","language-switch","header-126-no-menu"]:
            self.assertIn(marker, qa)
if __name__ == "__main__": unittest.main()
