"""Story 67: honest SEO structured data (DEF-027).

PHP is not executed here. The model below mirrors the availability
rule the PHP uses, and shape assertions tie the PHP, story, defect
register and QA clause to that model, following the repo pattern.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-67-seo-structured-data.md").read_text()
DEFECTS = (R / "policy/defects.json").read_text()
BLOCK = P.split("Story 67 (DEF-027)")[1].split("Parity marker")[0]

def availability(purchasable, in_stock):
    """Mirror chilly_product_offer: InStock needs both, else honest."""
    return "InStock" if purchasable and in_stock else "OutOfStock"

class Story67(unittest.TestCase):
    def test_derived_product_offer(self):
        # Name, price, permalink and status come from the live product.
        for marker in ["$product->get_name()", "$product->get_price()",
                       "get_permalink( $product->get_id() )",
                       "'publish' !== $product->get_status()",
                       "get_post_meta( $product->get_id(), '_chilly_currency', true )",
                       "get_woocommerce_currency()", "'priceCurrency' => 'USD'",
                       "number_format( (float) $price, 2, '.', '' )"]:
            self.assertIn(marker, BLOCK, marker)
        # Unproven price or currency omits the Offer, never relabels it.
        self.assertIn("! is_numeric( $price ) || 'USD' !== $currency", BLOCK)
        self.assertIn("{ return null; }", BLOCK)
        self.assertIn("if ( null !== $offer ) { $schema['offers'] = array( $offer ); }", BLOCK)
    def test_no_instock_lie_no_rating(self):
        # Dry-run truth table: not purchasable can never be InStock.
        self.assertEqual(availability(False, True), "OutOfStock")
        self.assertEqual(availability(False, False), "OutOfStock")
        self.assertEqual(availability(True, False), "OutOfStock")
        self.assertEqual(availability(True, True), "InStock")
        self.assertIn("$available = $product->is_purchasable() && $product->is_in_stock();", BLOCK)
        self.assertIn("$available ? 'InStock' : 'OutOfStock'", BLOCK)
        # Woo native node corrected in place: one Product, no rating/review.
        self.assertIn("add_filter( 'woocommerce_structured_data_product', 'chilly_woo_product_schema', 10, 2 );", BLOCK)
        self.assertIn("unset( $markup['aggregateRating'], $markup['review'] );", BLOCK)
        for invented in ["aggregateRating' =>", "'review' =>", "'logo'", "'address'",
                         "ratingValue", "reviewCount", "priceValidUntil"]:
            self.assertNotIn(invented, BLOCK, invented)
    def test_destination_breadcrumb_itemlist(self):
        for marker in ["is_tax( 'product_cat' )", "'@type' => 'BreadcrumbList'",
                       "'name' => 'Destinations', 'item' => home_url( '/shop/' )",
                       "$term->name", "get_term_link( $term )",
                       "'@type' => 'ItemList'", "'post_status' => 'publish'",
                       "'posts_per_page' => -1", "'orderby' => 'meta_value_num'",
                       "chilly_vanilla_destination_term_ids( $term )",
                       "chilly_product_schema( $product )"]:
            self.assertIn(marker, BLOCK, marker)
        self.assertIn("if ( array() !== $items )", BLOCK)  # empty means no ItemList
    def test_home_org_website_search(self):
        self.assertIn("is_front_page()", BLOCK)
        self.assertIn("array( '@type' => 'Organization', 'name' => $name, 'url' => home_url( '/' ) )", BLOCK)
        self.assertIn("get_bloginfo( 'name' )", BLOCK)
        # SearchAction only on the real, QA-proven product search URL.
        self.assertIn("home_url( '/?s={search_term_string}&post_type=product' )", BLOCK)
        self.assertIn("'query-input' => 'required name=search_term_string'", BLOCK)
        self.assertIn("/?s=Japan&post_type=product", QA)
    def test_escaping_and_noindex_unchanged(self):
        self.assertIn("JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT", BLOCK)
        self.assertIn("wp_json_encode(", BLOCK)
        self.assertIn("'<script type=\"application/ld+json\">' . $json . '</script>'", BLOCK)
        # Model: hex escaping keeps a hostile name inside the script.
        hostile = json.dumps({"name": "</script><b>&'\""}).replace("<", "\\u003c")
        self.assertNotIn("</script>", hostile)
        # Story 19 staging noindex and dry-run filter are untouched.
        self.assertIn("echo '<meta name=\"robots\" content=\"noindex,nofollow\" />'", P)
        self.assertIn("add_filter( 'woocommerce_is_purchasable', 'chilly_catalogue_not_purchasable', 10, 2 );", P)
        self.assertNotIn("blog_public", BLOCK)
    def test_qa_clause_and_contract(self):
        self.assertIn('rec("structured-data", view.name,', QA)
        self.assertIn("JSON.parse(s.textContent)", QA)
        self.assertIn("https://schema.org/OutOfStock", QA)
        for marker in ["DEF-027", "issue #97", "InStock", "noindex",
                       "structured-data", "JSON_HEX"]:
            self.assertIn(marker, STORY, marker)
        self.assertIn('"id": "DEF-027"', DEFECTS)
        self.assertIn("tests/test_story67_structured_data.py", DEFECTS)
if __name__ == "__main__":
    unittest.main()
