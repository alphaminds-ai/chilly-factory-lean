<?php
/**
 * Title: Hero Search
 * Slug: chilly-vanilla/hero-search
 * Categories: chilly
 * Description: One hero card, one heading, one pill destination search.
 * The search form itself is the plugin gap shortcode.
 *
 * @package chilly_vanilla
 */
?>
<!-- wp:group {"className":"chilly-hero"} -->
<div class="wp-block-group chilly-hero"><!-- wp:group {"className":"chilly-hero-card"} -->
<div class="wp-block-group chilly-hero-card"><!-- wp:paragraph {"className":"chilly-eyebrow"} --><p class="chilly-eyebrow">Travel eSIM, ready before you fly</p><!-- /wp:paragraph --><!-- wp:heading {"level":1,"fontSize":"hero"} --><h1 class="wp-block-heading has-hero-font-size">Land connected. Skip the roaming bill.</h1><!-- /wp:heading --><!-- wp:paragraph --><p>Search your destination, pick a plan, install by QR code, and turn on data when you arrive.</p><!-- /wp:paragraph --><!-- wp:html --><?php echo do_shortcode( '[chilly_destination_search]' ); ?><!-- /wp:html --><!-- wp:group {"className":"chilly-chips","layout":{"type":"flex","flexWrap":"wrap"}} -->
<div class="wp-block-group chilly-chips"><!-- wp:paragraph {"className":"chilly-chip"} --><p class="chilly-chip">Instant QR delivery</p><!-- /wp:paragraph --><!-- wp:paragraph {"className":"chilly-chip"} --><p class="chilly-chip">Keep your number</p><!-- /wp:paragraph --><!-- wp:paragraph {"className":"chilly-chip"} --><p class="chilly-chip">Fine print before checkout</p><!-- /wp:paragraph --></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
