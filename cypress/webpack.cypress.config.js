const path = require('path');

/**
 * Webpack config used ONLY by Cypress component testing
 * (cypress.config.js -> component.devServer.webpackConfig).
 *
 * This intentionally differs from the plugin's main webpack.config.js in
 * two ways:
 *   1. react/react-dom are NOT externalized - Cypress mounts components in
 *      a standalone browser context with no WordPress core scripts present,
 *      so React must be bundled normally.
 *   2. No MiniCssExtractPlugin / DependencyExtractionWebpackPlugin - those
 *      are specific to producing the plugin's enqueued production bundle
 *      and have no role in a component test sandbox. CSS is loaded inline
 *      via style-loader instead, which is simpler for a test runner.
 */
module.exports = {
	mode: 'development',
	devtool: 'inline-source-map',
	module: {
		rules: [
			{
				test: /\.(js|jsx)$/,
				exclude: /node_modules/,
				use: {
					loader: 'babel-loader',
					options: {
						presets: ['@babel/preset-env', '@babel/preset-react'],
					},
				},
			},
			{
				test: /\.s?css$/,
				use: ['style-loader', 'css-loader', 'postcss-loader', 'sass-loader'],
			},
			{
				test: /\.(png|jpe?g|gif|svg)$/i,
				type: 'asset/resource',
			},
			{
				test: /\.(woff|woff2|eot|ttf|otf)$/i,
				type: 'asset/resource',
			},
		],
	},
	resolve: {
		extensions: ['.js', '.jsx'],
		alias: {
			// Mirrors the plugin's real module structure 1:1 so component
			// specs can import with the exact same relative paths used in
			// assets/src, with no special-casing needed.
			'@': path.resolve(__dirname, '../assets/src'),
		},
	},
};
