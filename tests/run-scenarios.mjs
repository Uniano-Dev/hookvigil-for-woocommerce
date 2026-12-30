// Boots WordPress Playground with WooCommerce and the plugin, runs tests/scenarios/run-all.php.
// Usage: node tests/run-scenarios.mjs [phpVersion] [scenario numbers]   (default 7.4, all scenarios)
// WooCommerce: WWFW_WC=path/to/woocommerce.zip (default: wordpress.org). Order storage: WWFW_STORAGE=posts (default HPOS).
// Another script of tests/ instead of all scenarios: WWFW_RUN=probes/modified-dates.php.
// WordPress version: WWFW_WP=beta|nightly|7.1.5 (default latest), e.g. WWFW_WP=beta for the current release candidate.
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { readFileSync, writeFileSync, mkdtempSync } from 'node:fs';
import os from 'node:os';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const php = process.argv[2] || '7.4';
const cli = path.join(root, 'tools', 'node_modules', '@wp-playground', 'cli', 'wp-playground.js');

// The --php flag is ignored when a blueprint is passed, so the version goes into a temporary blueprint copy.
const blueprint = JSON.parse(readFileSync(path.join(root, 'tests', 'blueprint.json'), 'utf8'));
blueprint.preferredVersions = { php, wp: process.env.WWFW_WP || 'latest' };
const mounts = [];
if (process.env.WWFW_WC) {
  const zip = path.resolve(process.env.WWFW_WC);
  mounts.push('--mount-dir-before-install', path.dirname(zip), '/wcbuild');
  blueprint.steps[0].pluginData = { resource: 'vfs', path: `/wcbuild/${path.basename(zip)}` };
}
// Set explicitly: which storage a fresh install picks depends on WooCommerce and the database engine.
const storage = process.env.WWFW_STORAGE === 'posts' ? "'no'" : "'yes'";
blueprint.steps.splice(1, 0, {
  step: 'runPHP',
  code: `<?php require '/wordpress/wp-load.php'; wc_get_container()->get( Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\DataSynchronizer::class )->create_database_tables(); update_option( 'woocommerce_custom_orders_table_enabled', ${storage} );`,
});
// With WooCommerce 11.3.2 the option alone ended up as HPOS (2026-12-16); a must-use plugin keeps the choice.
blueprint.steps.splice(2, 0, {
  step: 'runPHP',
  code: `<?php @mkdir( '/wordpress/wp-content/mu-plugins' ); file_put_contents( '/wordpress/wp-content/mu-plugins/wwfw-storage.php', "<?php add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', static function () { return ${storage}; } );" );`,
});
// Arguments after the script do not reach PHP, so the scenario numbers go through a constant.
const only = process.argv.slice(3).filter((n) => /^\d\d$/.test(n));
if (only.length) {
  blueprint.steps.push({
    step: 'runPHP',
    code: `<?php file_put_contents( '/wordpress/wp-content/mu-plugins/wwfw-only.php', "<?php define( 'WWFW_T_ONLY', '${only.join(',')}' );" );`,
  });
}
const blueprintPath = path.join(mkdtempSync(path.join(os.tmpdir(), 'wwfw-')), 'blueprint.json');
writeFileSync(blueprintPath, JSON.stringify(blueprint));

const args = [
  cli, 'php',
  '--blueprint', blueprintPath,
  ...mounts,
  '--mount-dir', path.join(root, 'plugin', 'hookvigil-for-woocommerce'), '/wordpress/wp-content/plugins/hookvigil-for-woocommerce',
  '--mount-dir', path.join(root, 'tests'), '/tests',
  '--', `/tests/${process.env.WWFW_RUN || 'scenarios/run-all.php'}`,
];

const run = spawnSync(process.execPath, args, { encoding: 'utf8', env: { ...process.env, MSYS_NO_PATHCONV: '1' } });
const out = `${run.stdout || ''}${run.stderr || ''}`;
process.stdout.write(out);

const failed = /^FAIL:/m.test(out) || !/^RESULT:/m.test(out);
process.exit(failed ? 1 : 0);
