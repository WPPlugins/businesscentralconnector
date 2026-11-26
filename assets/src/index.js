/**
 * Build entry point for Business Central Connector assets.
 *
 * This entry exists to demonstrate (and verify in CI) the @wordpress/scripts
 * build pipeline. `npm run build` compiles it to assets/dist. Module assets
 * are hand-authored, browser-ready files in this directory (e.g.
 * role-pricing.{js,css}); future modules that need bundling/transpilation
 * import their sources here.
 */
import './style.scss';

// eslint-disable-next-line no-console
console.debug( 'Business Central Connector assets bundle loaded.' );
