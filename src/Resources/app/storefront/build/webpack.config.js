/**
 * Extends the storefront webpack config for this plugin only (6.6 and 6.7 load
 * Resources/app/storefront/build/webpack.config.js of a plugin and merge its result): the window
 * template aichat.plugin.html is imported as a string (webpack 5 "asset/source", no extra loader).
 */
module.exports = () => ({
    module: {
        rules: [
            {
                test: /aichat\.plugin\.html$/,
                type: 'asset/source',
            },
        ],
    },
});
