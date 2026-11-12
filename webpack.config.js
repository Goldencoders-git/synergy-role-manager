const path = require('path');
const MiniCssExtractPlugin = require('mini-css-extract-plugin');
const DependencyExtractionWebpackPlugin = require('@wordpress/dependency-extraction-webpack-plugin');

module.exports = (env, argv) => {
	const isProduction = argv.mode === 'production';

	return {
		entry: {
			app: path.resolve(__dirname, 'assets/src/index.js'),
		},
		output: {
			path: path.resolve(__dirname, 'dist'),
			filename: '[name].js',
			clean: true,
		},
		devtool: isProduction ? false : 'source-map',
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
					use: [
						MiniCssExtractPlugin.loader,
						'css-loader',
						'postcss-loader',
						'sass-loader',
					],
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
		},
		plugins: [
			new MiniCssExtractPlugin({
				filename: '[name].css',
			}),
			// Maps imports of react/react-dom/etc to the global `wp.element`
			// equivalents already enqueued by WordPress core where possible,
			// and generates assets/dist/app.asset.php with the correct
			// dependency array + version hash for wp_enqueue_script().
			new DependencyExtractionWebpackPlugin({
				injectPolyfill: false,
				combineAssets: false,
			}),
		],
		externals: {
			// Always rely on WordPress core's bundled React instances to avoid
			// shipping a duplicate copy and to prevent version mismatches.
			react: 'React',
			'react-dom': 'ReactDOM',
		},
	};
};
