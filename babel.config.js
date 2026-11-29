/**
 * Babel configuration for `wp-scripts build`.
 *
 * From @wordpress/scripts 28 on, JSX compiles to the automatic runtime, which needs the
 * `react-jsx-runtime` script that WordPress only ships from 6.6. This plugin supports
 * WordPress 6.3, so JSX compiles the classic way, as before: `createElement` imported from
 * `react`, a script WordPress has shipped since 5.0. Plugins run before presets, so the
 * classic transform handles all JSX before the preset's automatic one would see it.
 *
 * tests/unit.php checks that build/index.asset.php does not depend on `react-jsx-runtime`.
 */
module.exports = {
	presets: [ '@wordpress/babel-preset-default' ],
	plugins: [
		[
			'@wordpress/babel-plugin-import-jsx-pragma',
			{
				scopeVariable: 'createElement',
				scopeVariableFrag: 'Fragment',
				source: 'react',
				isDefault: false,
			},
		],
		[
			'@babel/plugin-transform-react-jsx',
			{
				runtime: 'classic',
				pragma: 'createElement',
				pragmaFrag: 'Fragment',
			},
		],
	],
};
