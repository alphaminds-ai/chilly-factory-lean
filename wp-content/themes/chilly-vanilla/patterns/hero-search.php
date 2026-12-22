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
<div class="wp-block-group chilly-hero-card"><!-- wp:paragraph {"className":"chilly-eyebrow"} --><p class="chilly-eyebrow">Travel eSIM, ready before you fly</p><!-- /wp:paragraph --><!-- wp:heading {"level":1,"fontSize":"hero"} --><h1 class="wp-block-heading has-hero-font-size">Land connected. Skip the roaming bill.</h1><!-- /wp:heading --><!-- wp:paragraph --><p>Search your destination, pick a plan, install by QR code, and turn on data when you arrive.</p><!-- /wp:paragraph --><!-- wp:shortcode -->[chilly_destination_search]<!-- /wp:shortcode --><!-- wp:html --><div class="chilly-chips"><p class="chilly-chip">Instant QR delivery</p><p class="chilly-chip">Keep your number</p><p class="chilly-chip">Fine print before checkout</p></div><!-- /wp:html --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->
