<?php
/** Title: Destination Picker
 * Slug: chilly-lean/destination-picker
 * Categories: chilly
 */
?>
<!-- wp:group {"style":{"spacing":{"padding":{"top":"56px","bottom":"56px","left":"24px","right":"24px"}}},"className":"chilly-section","layout":{"type":"constrained","contentSize":"1200px"}} -->
<div class="wp-block-group chilly-section" style="padding:56px 24px"><!-- wp:html --><div class="chilly-split"><div class="chilly-photo" role="img" aria-label="Original travel illustration"></div><div><!-- /wp:html --><!-- wp:heading {"fontSize":"h2"} --><h2 class="wp-block-heading has-h2-font-size">Pick your plan</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Plans below come from published products only, with every fact shown before checkout.</p><!-- /wp:paragraph --><!-- wp:html --><?php echo function_exists( 'chilly_lean_plans' ) ? chilly_lean_plans() : '<div class="chilly-empty"><strong>Plans updating — check back shortly.</strong></div>'; ?><!-- /wp:html --><!-- wp:html --><div class="chilly-fineprint"><div><strong>Speed and fair use</strong><br>Shown on each plan before checkout.</div><div><strong>Hotspot</strong><br>Allowed only where the plan says so.</div><div><strong>Network</strong><br>Named on the plan, never guessed.</div><div><strong>Validity and activation</strong><br>Starts when the plan first connects at your destination.</div></div></div></div><!-- /wp:html --></div>
<!-- /wp:group -->
