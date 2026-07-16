<?php
/**
 * Admin Scan Page Template
 *
 * Renders the scan runner and results table.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}
?>
<div class="wrap sac-admin-wrap">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Smart Accessibility Checker', 'smart-a11y-checker' ); ?></h1>
	<hr class="wp-header-end">

	<div class="sac-welcome-banner">
		<h2><?php esc_html_e( 'Accessibility Audit Hub', 'smart-a11y-checker' ); ?></h2>
		<p><?php esc_html_e( 'Run automated WCAG compliance checks on your site\'s pages and posts using axe-core. This tool performs automated checks only; some accessibility issues require manual review.', 'smart-a11y-checker' ); ?></p>
	</div>

	<div class="sac-main-grid">
		<!-- Left Panel: Page Selector & Controls -->
		<div class="sac-card sac-picker-card">
			<div class="sac-card-header">
				<h3><?php esc_html_e( 'Select Content to Scan', 'smart-a11y-checker' ); ?></h3>
				<div class="sac-search-box">
					<input type="text" id="sac-page-search" placeholder="<?php esc_attr_e( 'Search pages...', 'smart-a11y-checker' ); ?>">
				</div>
			</div>
			
			<div class="sac-filters">
				<button type="button" class="sac-filter-btn active" data-filter="all"><?php esc_html_e( 'All types', 'smart-a11y-checker' ); ?></button>
				<button type="button" class="sac-filter-btn" data-filter="page"><?php esc_html_e( 'Pages', 'smart-a11y-checker' ); ?></button>
				<button type="button" class="sac-filter-btn" data-filter="post"><?php esc_html_e( 'Posts', 'smart-a11y-checker' ); ?></button>
			</div>

			<div class="sac-table-scroll-container">
				<table class="wp-list-table widefat fixed striped table-view-list sac-picker-table">
					<thead>
						<tr>
							<td class="manage-column column-cb check-column">
								<input type="checkbox" id="sac-select-all">
							</td>
							<th scope="col" class="manage-column column-title column-primary"><?php esc_html_e( 'Title', 'smart-a11y-checker' ); ?></th>
							<th scope="col" class="manage-column column-type"><?php esc_html_e( 'Type', 'smart-a11y-checker' ); ?></th>
							<th scope="col" class="manage-column column-last-scan"><?php esc_html_e( 'Last Scan', 'smart-a11y-checker' ); ?></th>
						</tr>
					</thead>
					<tbody id="sac-picker-tbody">
						<tr>
							<td colspan="4" class="sac-loading-text"><?php esc_html_e( 'Loading scannable content...', 'smart-a11y-checker' ); ?></td>
						</tr>
					</tbody>
				</table>
			</div>

			<div class="sac-controls">
				<button type="button" id="sac-run-scan" class="sac-btn-run" disabled>
					<span class="dashicons dashicons-controls-play"></span>
					<?php esc_html_e( 'Run Scan Now', 'smart-a11y-checker' ); ?>
				</button>
				<span class="sac-warning-note">
					<span class="dashicons dashicons-warning" style="vertical-align: middle; font-size: 18px; margin-top: -2px; margin-right: 2px;"></span>
					<?php esc_html_e( 'Keep this tab open until scan completes.', 'smart-a11y-checker' ); ?>
				</span>
			</div>
		</div>

		<!-- Right Panel: Scanning Progress & Logs -->
		<div class="sac-card sac-progress-card sac-hidden" id="sac-progress-card">
			<div class="sac-card-header">
				<h3><?php esc_html_e( 'Scan Progress', 'smart-a11y-checker' ); ?></h3>
				<span class="sac-badge sac-badge-running" id="sac-scan-status-text"><?php esc_html_e( 'Initializing...', 'smart-a11y-checker' ); ?></span>
			</div>
			<div class="sac-progress-container">
				<div class="sac-progress-bar-bg">
					<div class="sac-progress-bar-fill" id="sac-progress-fill" style="width: 0%;"></div>
				</div>
				<div class="sac-progress-stats">
					<span id="sac-progress-text">0/0 pages</span>
					<span id="sac-progress-percent">0%</span>
				</div>
			</div>
			<div class="sac-current-url" id="sac-current-url-display"></div>
			<div class="sac-log-area" id="sac-scan-logs"></div>
		</div>
	</div>

	<!-- Results Listing Section -->
	<div class="sac-results-section">
		<h2><?php esc_html_e( 'Scan Results', 'smart-a11y-checker' ); ?></h2>
		
		<div class="sac-card sac-results-card">
			<table class="wp-list-table widefat fixed striped table-view-list sac-results-table">
				<thead>
					<tr>
						<th class="sac-expand-header-column">&nbsp;</th>
						<th scope="col" class="manage-column column-title column-primary"><?php esc_html_e( 'Page / Post', 'smart-a11y-checker' ); ?></th>
						<th scope="col" class="manage-column column-type"><?php esc_html_e( 'Type', 'smart-a11y-checker' ); ?></th>
						<th scope="col" class="manage-column column-severity sac-center"><?php esc_html_e( 'Critical', 'smart-a11y-checker' ); ?></th>
						<th scope="col" class="manage-column column-severity sac-center"><?php esc_html_e( 'Serious', 'smart-a11y-checker' ); ?></th>
						<th scope="col" class="manage-column column-severity sac-center"><?php esc_html_e( 'Moderate', 'smart-a11y-checker' ); ?></th>
						<th scope="col" class="manage-column column-severity sac-center"><?php esc_html_e( 'Minor', 'smart-a11y-checker' ); ?></th>
						<th scope="col" class="manage-column column-total sac-center"><?php esc_html_e( 'Total Issues', 'smart-a11y-checker' ); ?></th>
						<th scope="col" class="manage-column column-last-scan"><?php esc_html_e( 'Last Scanned', 'smart-a11y-checker' ); ?></th>
						<th scope="col" class="manage-column column-actions"><?php esc_html_e( 'Actions', 'smart-a11y-checker' ); ?></th>
					</tr>
				</thead>
				<tbody id="sac-results-tbody">
					<tr>
						<td colspan="10" class="sac-no-results"><?php esc_html_e( 'No scan results stored yet. Select pages above and run a scan.', 'smart-a11y-checker' ); ?></td>
					</tr>
				</tbody>
			</table>
		</div>
	</div>

	<!-- Invisible iframe container for scanning -->
	<div id="sac-iframe-container" style="display: none; visibility: hidden; width: 0; height: 0; overflow: hidden;"></div>
</div>
