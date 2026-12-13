/**
 * Editor stub for the CiteCue folder index block.
 *
 * The block is rendered on the server, so the editor only needs to know it
 * exists; without this WordPress shows it as "unsupported". No build step.
 */
( function ( wp ) {
	if ( ! wp || ! wp.blocks || ! wp.element ) {
		return;
	}

	var el = wp.element.createElement;

	wp.blocks.registerBlockType( 'citecue/folder-index', {
		apiVersion: 2,
		title: 'CiteCue folder index',
		category: 'widgets',
		icon: 'list-view',
		description: 'Lists the pages in this folder. CiteCue keeps it up to date.',
		supports: {
			inserter: false,
			html: false,
			reusable: false
		},
		edit: function () {
			return el(
				'p',
				{ className: 'citecue-folder-index-placeholder' },
				'CiteCue folder index: the list of this folder’s pages appears here on your site.'
			);
		},
		save: function () {
			return null;
		}
	} );
}( window.wp ) );
