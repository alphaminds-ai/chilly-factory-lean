<?php
/**
 * Title: Popular Destinations
 * Slug: chilly-vanilla/popular-destinations
 * Categories: chilly
 * Description: At most eight deduplicated destination cards from
 * published plans, then a Show all destinations button. Derivation
 * is the plugin gap shortcode; layout and skin stay native.
 *
 * @package chilly_vanilla
 */
?>
<!-- wp:group {"anchor":"destinations","className":"chilly-section","layout":{"type":"constrained","contentSize":"1200px"}} -->
<div class="wp-block-group chilly-section" id="destinations"><!-- wp:heading {"fontSize":"h2"} --><h2 class="wp-block-heading has-h2-font-size">Popular destinations</h2><!-- /wp:heading --><!-- wp:paragraph --><p>A few places travellers pick often, from published plans only. Prices are the lowest published plan for each destination.</p><!-- /wp:paragraph --><!-- wp:html --><?php echo do_shortcode( '[chilly_popular_destinations]' ); ?><!-- /wp:html --></div>
<!-- /wp:group -->
