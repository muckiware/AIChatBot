/**
 * Storefront entry of AiChatPlugin (built by bin/build-js.sh). The plugin name "Aichat" makes the
 * base class read its options from data-aichat-options.
 */
import AichatPlugin from './plugin/aichat/aichat.plugin';

window.PluginManager.register('Aichat', AichatPlugin, '[data-aichat]');
