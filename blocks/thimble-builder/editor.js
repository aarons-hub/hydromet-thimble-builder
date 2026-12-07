( function ( blocks, element, blockEditor ) {
	const el = element.createElement;
	blocks.registerBlockType( 'hydromet/thimble-builder', {
		edit: function Edit() {
			const props = blockEditor.useBlockProps( {
				style: { border: '1px dashed #8a949c', borderRadius: '6px', padding: '24px', background: '#f3f6f8', color: '#14181c' },
			} );
			return el(
				'div',
				props,
				el( 'strong', null, 'Flanged thimble builder' ),
				el( 'p', { style: { margin: '6px 0 0' } }, 'The 3D builder, DXF download and quote form appear here on the published page.' )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor );
