/**
 * Block icon: the plugin icon (a frame with a grid of tiles) at 24×24.
 *
 * block.json carries the same SVG as a string, for the "Blocks" list on the WordPress.org plugin
 * page; the editor uses this one. Change both together (tests/unit.php compares them).
 */
const TEAL = '#3a969f';
const NAVY = '#3b556e';
const LIGHT = '#95c7c6';

const tiles = [
	[ TEAL, TEAL, NAVY, NAVY ],
	[ LIGHT, NAVY, TEAL, NAVY ],
	[ NAVY, NAVY, LIGHT, NAVY ],
];

const icon = (
	<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false">
		<rect x="1.75" y="3.25" width="20.5" height="17.5" rx="3" fill="none" stroke={ NAVY } strokeWidth="1.5" />
		{ tiles.map( ( row, r ) =>
			row.map( ( color, c ) => (
				<rect key={ `${ r }-${ c }` } x={ 4.25 + c * 4 } y={ 5.875 + r * 4.25 } width="3.5" height="3.75" rx="0.75" fill={ color } />
			) )
		) }
	</svg>
);

export default icon;
