<?php
/**
 * Plugin Name: Meta Conductor
 * Plugin URI: https://github.com/davidofchatham/meta-conductor
 * Description: Unified meta and taxonomy management with hierarchical inheritance, entity relationships, and intelligent automation
 * Version: 0.13.0
 * Author: David Mitchell (Bridge Web Solutions) and Claude AI
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: meta-conductor
 * Requires PHP: 8.1
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('META_CONDUCTOR_VERSION', '0.13.0');
define('META_CONDUCTOR_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('META_CONDUCTOR_PLUGIN_URL', plugin_dir_url(__FILE__));

// PSR-4 autoloader base path (Phase 2a). Same value as
// META_CONDUCTOR_PLUGIN_DIR; the kebab autoloader keys off this.
define('BWS_META_CONDUCTOR_PATH', plugin_dir_path(__FILE__));

// Composer autoloader (WP Wireframe + magewirephp/validation), required when
// this file loads, NOT inside bws_meta_manager_init(). From Wireframe 1.1 the
// copies bundled on a site register with a shared registry, which locks the
// newest one at plugins_loaded (priority PHP_INT_MIN). A copy registered later
// is never considered, so loading this on plugins_loaded p10 would let any
// older copy that registered in time serve our pages. The PHP floor gates it
// because the vendored code needs 8.1 syntax; init() shows the notice.
if (version_compare(PHP_VERSION, '8.1', '>=') && file_exists(META_CONDUCTOR_PLUGIN_DIR . 'vendor/autoload.php')) {
    require_once META_CONDUCTOR_PLUGIN_DIR . 'vendor/autoload.php';
}

/**
 * Check if BWS Meta Manager class exists to prevent conflicts
 */
if (!function_exists('bws_meta_manager_init')) {

    /**
     * Initialize the BWS Meta Manager
     */
    function bws_meta_manager_init() {
        // Check PHP version
        if (version_compare(PHP_VERSION, '8.1', '<')) {
            add_action('admin_notices', 'bws_meta_manager_php_version_notice');
            return;
        }

        // PSR-4 autoloader for plugin classes (BWS\MetaConductor\). Loaded after
        // the composer autoloader so namespaced classes that extend or implement
        // vendor types (e.g. Wireframe) resolve. Replaces the former manual
        // require_once chain — every includes/ class is now autoloaded on demand.
        require_once BWS_META_CONDUCTOR_PATH . 'autoload.php';

        // Plugin Update Checker — pulls updates from public GitHub releases.
        // Matches the release ZIP attached by .github/workflows/release.yml on each
        // `v*` tag. Slug must equal the installed plugin folder (meta-conductor).
        if (file_exists(META_CONDUCTOR_PLUGIN_DIR . 'libs/plugin-update-checker/plugin-update-checker.php')) {
            require_once META_CONDUCTOR_PLUGIN_DIR . 'libs/plugin-update-checker/plugin-update-checker.php';

            $bws_mc_update_checker = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
                'https://github.com/davidofchatham/meta-conductor/',
                __FILE__,
                'meta-conductor'
            );

            // Use GitHub Releases (not branch tips) and the attached ZIP asset.
            // Asset filename is versioned (meta-conductor-X.Y.Z.zip), so match by
            // regex rather than relying on PUC's exact-name auto-picker.
            // Constant read off the instance: a hard-coded v6pN namespace breaks on a library upgrade.
            $bws_mc_api = $bws_mc_update_checker->getVcsApi();
            $bws_mc_api->enableReleaseAssets('/meta-conductor-[\d.]+\.zip/', $bws_mc_api::REQUIRE_RELEASE_ASSETS);
        }

        // Wireframe bootstrap (Phase 2c pilot — runs alongside legacy UI until verified).
        // Must register on both admin requests (for menu) and REST requests (for save endpoint),
        // so no is_admin() gate. Classes autoloaded via autoload.php (no manual require).
        if (class_exists(\Wireframe\App::class)) {
            \BWS\MetaConductor\Admin\WireframeBootstrap::init();

            // Diagnostics subpage. Dev sections gated on WP_DEBUG; future
            // user-level sections gated on filter `bws_meta_conductor_show_diagnostics`.
            if (is_admin()) {
                \BWS\MetaConductor\Admin\Diagnostics::init();
            }
        }

        // Initialize the plugin. All includes/ classes resolve through the PSR-4
        // autoloader registered above — storage, core, handlers, and the main
        // class are pulled in on first reference.
        \BWS\MetaConductor\TaxonomyManager::get_instance();
    }

    /**
     * Display PHP version notice
     */
    function bws_meta_manager_php_version_notice() {
        echo '<div class="notice notice-error"><p>';
        echo esc_html__('Meta Conductor requires PHP 8.1 or higher. Please update your PHP version.', 'meta-conductor');
        echo '</p></div>';
    }

    // Initialize the plugin
    add_action('plugins_loaded', 'bws_meta_manager_init');

    // Legacy function name for backward compatibility
    function bws_taxonomy_manager_init() {
        bws_meta_manager_init();
    }
    
    /**
     * Plugin activation hook
     */
	function bws_taxonomy_manager_activate() {
		// Check PHP version
		if (version_compare(PHP_VERSION, '8.1', '<')) {
			deactivate_plugins(plugin_basename(__FILE__));
			wp_die(
				__('Meta Conductor requires PHP 8.1 or higher. Please update your PHP version.', 'meta-conductor'),
				__('Plugin Activation Error', 'meta-conductor'),
				array('back_link' => true)
			);
		}
		
		// Seed default options. Key must match BWS_Option_Rule_Storage::OPTION_NAME.
		// Hard-coded literal because storage class isn't loaded during activation hook.
		if (!get_option('bws_meta_conductor_settings')) {
			add_option('bws_meta_conductor_settings', array(
				'term_rules' => array(),
				'format_rules' => array(),
				'conflict_handling' => array(),
			));
		}

		// Clean up legacy option keys from old dev builds. Nothing has shipped
		// to a deployment yet, so no data migration is needed.
		delete_option('bws_taxonomy_manager_settings');
		delete_option('bws_taxonomy_manager_version');
		
		// Set activation flag for welcome screen
		set_transient('bws_taxonomy_manager_activated', true, 30);
		
		// Flush rewrite rules
		flush_rewrite_rules();
	}
    
    /**
     * Plugin deactivation hook
     */
	function bws_taxonomy_manager_deactivate() {
		// Clear scheduled events
		wp_clear_scheduled_hook('bws_taxonomy_manager_cleanup');
		if (class_exists(\BWS\MetaConductor\Core\TemporalSweep::class)) {
			\BWS\MetaConductor\Core\TemporalSweep::unschedule();
		}
		
		// Clear any transients
		delete_transient('bws_taxonomy_manager_activated');
		
		// Optional: Clear term level cache
		bws_taxonomy_manager_clear_caches();
		
		// Flush rewrite rules
		flush_rewrite_rules();
	}

	/**
	 * Plugin uninstall, run by uninstall.php when the plugin is deleted.
	 *
	 * Always clears what is useless without the plugin: cron events,
	 * transients, caches and the dead tables. The rules, every other option
	 * and the plugin's post bookkeeping go only when the General tab's
	 * "Delete all data" toggle (`delete_data_on_uninstall`) is on, so a
	 * delete-and-reinstall keeps the rules by default.
	 *
	 * Single site only: on multisite WordPress runs this once, in the main
	 * site's context, and other sites keep their data.
	 *
	 * Literal names throughout: the plugin is inactive, so no autoloader.
	 */
	function meta_conductor_uninstall() {
		$settings = get_option('bws_meta_conductor_settings');
		$delete_data = is_array($settings) && ($settings['delete_data_on_uninstall'] ?? false) === true;

		delete_transient('bws_taxonomy_manager_activated');
		delete_transient('bws_taxonomy_manager_warnings');

		wp_clear_scheduled_hook('bws_taxonomy_manager_cleanup');
		foreach (array('hourly', 'daily') as $tier) {
			wp_clear_scheduled_hook('meta_conductor_temporal_sweep_' . $tier);
			wp_clear_scheduled_hook('meta_conductor_temporal_sweep_' . $tier . '_more');
		}

		bws_meta_conductor_drop_unused_tables();
		bws_taxonomy_manager_clear_caches();

		if (!$delete_data) {
			return;
		}

		foreach (array(
			'bws_meta_conductor_settings',
			'bws_meta_conductor_version',
			'bws_meta_conductor_apply',
			'bws_mc_collision_warnings',
			'bws_mc_slug_escalation_schema',
			'bws_mc_rule_type_id_schema',
			'bws_mc_related_post_merge_schema',
			'bws_title_slug_rule_status',
			'bws_taxonomy_manager_settings', // legacy
			'bws_taxonomy_manager_version',  // legacy
			'external_updates-meta-conductor', // Plugin Update Checker state
		) as $option) {
			delete_option($option);
		}
		foreach (array('hourly', 'daily') as $tier) {
			delete_option('bws_mc_temporal_last_run_' . $tier);
			delete_option('bws_mc_temporal_cursor_' . $tier);
		}

		foreach (array('_bws_auto_terms', '_bws_raw_title', '_bws_applied_title') as $meta_key) {
			delete_post_meta_by_key($meta_key);
		}
	}
	
	/**
	 * Clear all plugin caches
	 */
	function bws_taxonomy_manager_clear_caches() {
		// Clear term level cache
		wp_cache_delete('bws_term_levels', 'bws_taxonomy_manager');
		
		// Clear any other plugin-specific caches
		wp_cache_flush_group('bws_taxonomy_manager');
	}
	
	/**
	 * Check for plugin updates and migrations.
	 *
	 * Tracks the installed version under `bws_meta_conductor_version`. A data
	 * migration gates on the data (its class's run() check or a schema flag),
	 * never on a version compare: a dev build may not bump the version.
	 */
	function bws_taxonomy_manager_check_version() {
		$current_version = get_option('bws_meta_conductor_version');

		// FW-51 03: title/slug `date_escalation` + `date_field` become `slug_escalation`.
		// Gated by its own schema flag rather than the version compare below so a
		// dev build that has not bumped the version still migrates. Remove one minor
		// release after it ships (with the class, its harness and its flag option).
		// The PHP floor guard: below 8.1 the plugin autoloader is never required.
		if (version_compare(PHP_VERSION, '8.1', '>=') && \BWS\MetaConductor\Storage\SlugEscalationMigration::run()) {
			\BWS\MetaConductor\Storage\StorageFactory::get_instance()->clear_cache();
		}

		// FW-63: the seven old rule-type ids become the ids that read like their
		// labels. Same gating and PHP-floor reasoning as above. MUST run after the
		// escalation rewrite, which still matches the old `title_slug_rules` string.
		// The migrations are deleted one minor release after they ship, the
		// escalation one first (each with its class, harness and flag option).
		if (version_compare(PHP_VERSION, '8.1', '>=') && \BWS\MetaConductor\Storage\RuleTypeIdMigration::run()) {
			\BWS\MetaConductor\Storage\StorageFactory::get_instance()->clear_cache();
		}

		// FW-61: `propagation_rules` and `related_post_terms_rules` rows become
		// `terms_from_related_post` (relationship parent / acf). Same gating and
		// PHP-floor reasoning; runs directly after the id rewrite, and is deleted
		// one minor release after it ships (class, harness, flag option).
		if (version_compare(PHP_VERSION, '8.1', '>=') && \BWS\MetaConductor\Storage\RelatedPostMergeMigration::run()) {
			\BWS\MetaConductor\Storage\StorageFactory::get_instance()->clear_cache();
		}

		// FW-3: the temporal sweep's cron events. Every request rather than on
		// activation or a version change: the autoloader is not loaded during the
		// activation hook, and a reactivation changes no version.
		if (version_compare(PHP_VERSION, '8.1', '>=')) {
			\BWS\MetaConductor\Core\TemporalSweep::schedule();
		}

		if ($current_version !== META_CONDUCTOR_VERSION) {
			// The Data Conversion page was deleted with the Apply page's arrival.
			// Its hourly cleanup event would otherwise keep firing into a hook
			// nothing listens on. Idempotent.
			wp_clear_scheduled_hook('bws_meta_manager_conversion_cleanup');
			// Likewise the date window's old daily sweep (FW-3).
			wp_clear_scheduled_hook('bws_taxonomy_manager_cleanup');

			// No table the plugin ever created has a reader or writer left. Idempotent.
			bws_meta_conductor_drop_unused_tables();

			// The General tab's bulk-actions toggle was deleted: nothing ever
			// read it. Drop its stored value. Idempotent.
			$settings = get_option('bws_meta_conductor_settings');
			if (is_array($settings) && array_key_exists('manual_processing_enabled', $settings)) {
				unset($settings['manual_processing_enabled']);
				update_option('bws_meta_conductor_settings', $settings);
			}

			// Title/slug's per-rule status record was deleted: nothing read it, and
			// it was keyed on a positional id that a reorder repoints. Idempotent.
			delete_option('bws_title_slug_rule_status');

			// The pre-0.8.0 migrations were deleted; their schema flags gate nothing. Idempotent.
			delete_option('bws_mc_acfref_schema');
			delete_option('bws_mc_kind_schema');

			update_option('bws_meta_conductor_version', META_CONDUCTOR_VERSION);
			bws_taxonomy_manager_clear_caches();
		}
	}

	/**
	 * Drop every table the plugin has ever created.
	 *
	 * None has a reader or writer left: the conversion tool's scratch tables
	 * went with that tool, the run log with the deleted rule engine (#26), and
	 * the relationship log and batch queue never had either. Legacy names are
	 * included so an install from any past version is left clean. Called from
	 * the upgrade routine and from uninstall.
	 */
	function bws_meta_conductor_drop_unused_tables() {
		global $wpdb;

		$tables = [
			'bws_acf_conversion_preview',
			'bws_acf_conversion_sessions',
			'bws_meta_conductor_log',
			'bws_meta_manager_log',
			'bws_taxonomy_manager_log',
			'bws_relationship_log',
			'bws_batch_queue',
		];
		foreach ($tables as $t) {
			$table_name = $wpdb->prefix . $t;
			$wpdb->query("DROP TABLE IF EXISTS `$table_name`"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Register activation/deactivation hooks
	 */
	register_activation_hook(__FILE__, 'bws_taxonomy_manager_activate');
	register_deactivation_hook(__FILE__, 'bws_taxonomy_manager_deactivate');
	// Uninstall: uninstall.php calls meta_conductor_uninstall().

	/**
	 * Check version on `init` priority 5, BEFORE WireframeBootstrap::boot()
	 * (priority 10) and on every request type. On `admin_init` the boot-time
	 * title repair re-snapshotted `row_title` from the still-old rule-type ids
	 * (baking "unknown rule type" into storage) before the id migration ran,
	 * and front-end, cron and REST requests skipped the migration entirely.
	 */
	add_action('init', 'bws_taxonomy_manager_check_version', 5);
	
	/**
	 * Show admin notice after activation
	 */
	add_action('admin_notices', function() {
		if (get_transient('bws_taxonomy_manager_activated')) {
			delete_transient('bws_taxonomy_manager_activated');
			?>
			<div class="notice notice-success is-dismissible">
				<p>
					<strong><?php esc_html_e('Meta Conductor', 'meta-conductor'); ?></strong>
					<?php esc_html_e('has been activated successfully!', 'meta-conductor'); ?>
					<a href="<?php echo esc_url(admin_url('admin.php?page=meta-conductor')); ?>" class="button button-primary" style="margin-left: 10px;">
						<?php esc_html_e('Configure Rules', 'meta-conductor'); ?>
					</a>
				</p>
			</div>
			<?php
		}
	});
	
	/**
	 * Add action links to plugin page
	 */
	add_filter('plugin_action_links_' . plugin_basename(__FILE__), function($links) {
		$settings_link = '<a href="' . esc_url(admin_url('admin.php?page=meta-conductor')) . '">' . esc_html__('Settings', 'meta-conductor') . '</a>';
		array_unshift($links, $settings_link);

		return $links;
	});
	
	/**
	 * Add plugin row meta
	 */
	add_filter('plugin_row_meta', function($plugin_meta, $plugin_file) {
		if (plugin_basename(__FILE__) === $plugin_file) {
			$plugin_meta[] = '<a href="https://github.com/davidofchatham/meta-conductor" target="_blank">' . esc_html__('GitHub', 'meta-conductor') . '</a>';
		}
		return $plugin_meta;
	}, 10, 2);
	
	/**
	 * Check system requirements on activation
	 */
	function bws_taxonomy_manager_check_requirements() {
		$errors = array();
		
		// Check PHP version
		if (version_compare(PHP_VERSION, '8.1', '<')) {
			$errors[] = sprintf(
				__('Meta Conductor requires PHP 8.1 or higher. You are running PHP %s.', 'meta-conductor'),
				PHP_VERSION
			);
		}
		
		// Check WordPress version
		if (version_compare(get_bloginfo('version'), '5.0', '<')) {
			$errors[] = sprintf(
				__('Meta Conductor requires WordPress 5.0 or higher. You are running WordPress %s.', 'meta-conductor'),
				get_bloginfo('version')
			);
		}
		
		// Warn about missing recommended plugins
		$warnings = array();
		
		if (!function_exists('get_field')) {
			$warnings[] = __('ACF Pro is not active. Related post terms functionality will be limited.', 'meta-conductor');
		}

		// Display errors and warnings
		if (!empty($errors)) {
			$error_message = '<h3>' . __('Meta Conductor Requirements Not Met', 'meta-conductor') . '</h3>';
			$error_message .= '<ul><li>' . implode('</li><li>', $errors) . '</li></ul>';
			
			wp_die($error_message, __('Plugin Activation Error', 'meta-conductor'), array('back_link' => true));
		}
		
		if (!empty($warnings) && is_admin()) {
			set_transient('bws_taxonomy_manager_warnings', $warnings, 300); // 5 minutes
		}
	}
	
	/**
	 * Warn a site still holding pre-0.8.0 rule rows: the migration off them was
	 * deleted, so they run nothing until the site updates through 0.9.x.
	 */
	add_action('admin_notices', function() {
		if (!current_user_can('manage_options') || !class_exists(\BWS\MetaConductor\Storage\OptionRuleStorage::class)) {
			return;
		}
		$stored = \BWS\MetaConductor\Storage\StorageFactory::get_instance()->get_raw_settings();
		if (!\BWS\MetaConductor\Storage\OptionRuleStorage::holds_pre_08_rows($stored)) {
			return;
		}
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e('Meta Conductor', 'meta-conductor'); ?></strong>
				<?php esc_html_e('found rules saved by a version older than 0.8.0. This version cannot read them, so none of them are running. Install a 0.9.x release first, load the Meta Conductor settings page once, then update to this version.', 'meta-conductor'); ?>
			</p>
		</div>
		<?php
	});

	/**
	 * Show requirement warnings
	 */
	add_action('admin_notices', function() {
		$warnings = get_transient('bws_taxonomy_manager_warnings');
		
		if ($warnings) {
			delete_transient('bws_taxonomy_manager_warnings');
			?>
			<div class="notice notice-warning is-dismissible">
				<h3><?php _e('Meta Conductor Recommendations', 'meta-conductor'); ?></h3>
				<ul>
					<?php foreach ($warnings as $warning): ?>
						<li><?php echo esc_html($warning); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php
		}
	});
	
	/**
	 * Add system check to activation
	 */
	add_action('activate_' . plugin_basename(__FILE__), 'bws_taxonomy_manager_check_requirements');
}
