<?php
/** Title: Destinations
 * Slug: chilly-lean/destinations
 * Categories: chilly
 */
?>
<!-- wp:group {"anchor":"destinations","style":{"spacing":{"padding":{"top":"56px","bottom":"56px","left":"24px","right":"24px"}}},"className":"chilly-section","layout":{"type":"constrained","contentSize":"1200px"}} -->
<div class="wp-block-group chilly-section" id="destinations" style="padding:56px 24px"><!-- wp:heading {"fontSize":"h2"} --><h2 class="wp-block-heading has-h2-font-size">Popular destinations</h2><!-- /wp:heading --><!-- wp:paragraph --><p>A few places travellers pick often, from published plans only. Prices are the lowest published plan for each destination.</p><!-- /wp:paragraph --><!-- wp:html --><?php echo function_exists( 'chilly_lean_popular_destinations' ) ? chilly_lean_popular_destinations() : '<div class="chilly-empty"><strong>Plans updating — check back shortly.</strong></div>'; ?><!-- /wp:html --></div>
<!-- /wp:group -->
