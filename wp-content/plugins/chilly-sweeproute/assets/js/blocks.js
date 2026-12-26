/* Story 160 Blocks checkout: label only; server creates the invoice. */
( function () {
	var registry = window.wc.wcBlocksRegistry;
	var settings = window.wc.wcSettings.getSetting( 'chilly_sweeproute_data', {} );
	var decode = window.wp.htmlEntities.decodeEntities;
	var el = window.wp.element.createElement;
	var Label = function () {
		return el( 'span', null, decode( settings.title || 'USDC (Base Sepolia testnet)' ) );
	};
	var Content = function () {
		return el( 'div', null, decode( settings.description || '' ) );
	};
	registry.registerPaymentMethod( {
		name: 'chilly_sweeproute',
		label: el( Label ),
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function ( args ) {
			/* USD only, checked here and again on the server. */
			if ( settings.currency !== 'USD' ) {
				return false;
			}
			var totals = args && args.cartTotals;
			/* Missing totals fail closed: no USD proof, no method. */
			return !! totals && totals.currency_code === 'USD';
		},
		ariaLabel: decode( settings.title || 'USDC (Base Sepolia testnet)' ),
		supports: { features: settings.supports || [ 'products' ] }
	} );
} )();
