<?php
/** Title: Destinations
 * Slug: chilly-lean/destinations
 * Categories: chilly
 */
?>
<!-- wp:group {"anchor":"destinations","style":{"spacing":{"padding":{"top":"56px","bottom":"56px","left":"24px","right":"24px"}}},"className":"chilly-section","layout":{"type":"constrained","contentSize":"1200px"}} -->
<div class="wp-block-group chilly-section" id="destinations" style="padding:56px 24px"><!-- wp:heading {"fontSize":"h2"} --><h2 class="wp-block-heading has-h2-font-size">Popular destinations</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Destinations and prices come from published plans only. If a destination is not listed, its plans are not live yet.</p><!-- /wp:paragraph --><!-- wp:html --><p class="chilly-tabs"><span class="is-active">Country</span><span>Region</span></p><!-- /wp:html --><!-- wp:html --><?php echo function_exists( 'chilly_lean_destinations' ) ? chilly_lean_destinations() : '<div class="chilly-empty"><strong>Plans updating — check back shortly.</strong></div>'; ?><!-- /wp:html --></div>
<!-- /wp:group -->
