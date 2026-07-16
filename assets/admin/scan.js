/**
 * Smart Accessibility Checker — Admin Scan Runner
 */

(function() {
	'use strict';

	// Cache DOM elements.
	const pickerTbody = document.getElementById('sac-picker-tbody');
	const resultsTbody = document.getElementById('sac-results-tbody');
	const runScanBtn = document.getElementById('sac-run-scan');
	const selectAllCb = document.getElementById('sac-select-all');
	const searchInput = document.getElementById('sac-page-search');
	const filterButtons = document.querySelectorAll('.sac-filters button');
	
	const progressCard = document.getElementById('sac-progress-card');
	const progressFill = document.getElementById('sac-progress-fill');
	const progressText = document.getElementById('sac-progress-text');
	const progressPercent = document.getElementById('sac-progress-percent');
	const currentUrlDisplay = document.getElementById('sac-current-url-display');
	const logArea = document.getElementById('sac-scan-logs');
	const statusBadge = document.getElementById('sac-scan-status-text');
	const iframeContainer = document.getElementById('sac-iframe-container');

	// Local State.
	let scannableItems = [];
	let filteredItems = [];
	let axeSource = '';
	let activeFilter = 'all';
	let searchQuery = '';
	let isScanning = false;

	// Initialize the page.
	document.addEventListener('DOMContentLoaded', function() {
		preloadAxe();
		fetchContent();
		initEvents();
	});

	/**
	 * Preloads the axe-core library from local file.
	 */
	function preloadAxe() {
		fetch(sacData.axe_script_url)
			.then(res => {
				if (!res.ok) throw new Error('Network error fetching axe-core');
				return res.text();
			})
			.then(text => {
				axeSource = text;
				console.log('Smart Accessibility Checker: axe-core preloaded successfully.');
			})
			.catch(err => {
				console.error('Smart Accessibility Checker: Failed to load axe-core.', err);
				addLog('System Error: Failed to pre-load axe-core library. Scans will fail.', 'error');
			});
	}

	/**
	 * Fetches all scannable posts/pages.
	 */
	function fetchContent() {
		pickerTbody.innerHTML = `<tr><td colspan="4" class="sac-loading-text">Fetching scannable posts...</td></tr>`;

		fetch(sacData.scannable_endpoint, {
			headers: { 'X-WP-Nonce': sacData.nonce }
		})
		.then(res => {
			if (!res.ok) throw new Error('API failed to return scannable items');
			return res.json();
		})
		.then(data => {
			scannableItems = data.items || [];
			applyFilters();
			renderResultsTable();
		})
		.catch(err => {
			console.error(err);
			pickerTbody.innerHTML = `<tr><td colspan="4" class="sac-loading-text" style="color: #ef4444;">Failed to load scannable content: ${err.message}</td></tr>`;
		});
	}

	/**
	 * Binds event listeners.
	 */
	function initEvents() {
		// Run scan button click.
		runScanBtn.addEventListener('click', startScanFlow);

		// Select All checkbox.
		selectAllCb.addEventListener('change', function() {
			const checked = this.checked;
			const checkboxes = pickerTbody.querySelectorAll('.sac-picker-cb');
			checkboxes.forEach(cb => {
				cb.checked = checked;
			});
			updateRunButtonState();
		});

		// Search input.
		searchInput.addEventListener('input', function(e) {
			searchQuery = e.target.value.toLowerCase().trim();
			applyFilters();
		});

		// Filter buttons.
		filterButtons.forEach(btn => {
			btn.addEventListener('click', function() {
				filterButtons.forEach(b => b.classList.remove('active'));
				this.classList.add('active');
				activeFilter = this.dataset.filter;
				applyFilters();
			});
		});

		// Results table expand button clicks.
		resultsTbody.addEventListener('click', function(e) {
			const toggle = e.target.closest('.sac-expand-toggle');
			if (toggle) {
				const postId = toggle.dataset.post;
				const detailsRow = document.getElementById(`sac-details-row-${postId}`);
				if (!detailsRow) return;

				if (toggle.classList.contains('active')) {
					toggle.classList.remove('active');
					detailsRow.classList.add('sac-hidden');
				} else {
					toggle.classList.add('active');
					detailsRow.classList.remove('sac-hidden');
					loadRowDetails(postId, detailsRow);
				}
			}

			// Single row rescan button click.
			const rescanBtn = e.target.closest('.sac-btn-rescan');
			if (rescanBtn) {
				const postId = parseInt(rescanBtn.dataset.post, 10);
				const item = scannableItems.find(i => i.id === postId);
				if (item) {
					runSingleRowScan(item);
				}
			}
		});
	}

	/**
	 * Applies active post_type filters and search query.
	 */
	function applyFilters() {
		filteredItems = scannableItems.filter(item => {
			// Type match
			if (activeFilter !== 'all' && item.type !== activeFilter) {
				return false;
			}
			// Search match
			if (searchQuery !== '' && !item.title.toLowerCase().includes(searchQuery)) {
				return false;
			}
			return true;
		});

		renderPickerTable();
	}

	/**
	 * Renders the content picker table.
	 */
	function renderPickerTable() {
		if (filteredItems.length === 0) {
			pickerTbody.innerHTML = `<tr><td colspan="4" class="sac-loading-text">No matching content found.</td></tr>`;
			selectAllCb.checked = false;
			updateRunButtonState();
			return;
		}

		let html = '';
		filteredItems.forEach(item => {
			const dateStr = item.last_scan ? formatDate(item.last_scan) : 'Never Scanned';
			html += `
				<tr data-type="${item.type}">
					<th class="check-column">
						<input type="checkbox" class="sac-picker-cb" value="${item.id}">
					</th>
					<td class="column-title column-primary">
						<strong><a class="row-title" href="${item.url}" target="_blank">${escapeHtml(item.title)}</a></strong>
					</td>
					<td class="column-type">${escapeHtml(capitalizeFirst(item.type))}</td>
					<td class="column-last-scan">${dateStr}</td>
				</tr>
			`;
		});

		pickerTbody.innerHTML = html;

		// Bind checkbox changes.
		pickerTbody.querySelectorAll('.sac-picker-cb').forEach(cb => {
			cb.addEventListener('change', updateRunButtonState);
		});

		selectAllCb.checked = false;
		updateRunButtonState();
	}

	/**
	 * Updates the state of the scan execution button.
	 */
	function updateRunButtonState() {
		if (isScanning) {
			runScanBtn.disabled = true;
			return;
		}
		const checked = pickerTbody.querySelectorAll('.sac-picker-cb:checked').length;
		runScanBtn.disabled = checked === 0;
	}

	/**
	 * Starts the asynchronous iframe scan execution queue.
	 */
	function startScanFlow() {
		if (isScanning) return;

		const checkedCbs = pickerTbody.querySelectorAll('.sac-picker-cb:checked');
		const idsToScan = Array.from(checkedCbs).map(cb => parseInt(cb.value, 10));
		
		const queue = scannableItems.filter(item => idsToScan.includes(item.id));
		if (queue.length === 0) return;

		isScanning = true;
		updateRunButtonState();

		// Show progress card.
		progressCard.classList.remove('sac-hidden');
		logArea.innerHTML = '';
		statusBadge.className = 'sac-badge sac-badge-running';
		statusBadge.textContent = 'Scanning...';

		addLog(`Starting scan queue of ${queue.length} page(s)...`, 'info');

		scanQueue(queue);
	}

	/**
	 * Loops through scannable queue sequentially.
	 */
	async function scanQueue(queue) {
		const total = queue.length;
		let current = 0;

		updateProgressBar(current, total);

		for (const page of queue) {
			current++;
			updateProgressBar(current, total);
			currentUrlDisplay.textContent = `Scanning: ${page.title} (${page.url})`;
			addLog(`Starting scan on: ${page.title}...`, 'info');

			try {
				const violations = await scanSinglePage(page);
				addLog(`Scan complete. Found ${violations.length} accessibility issue(s). Saving...`, 'info');
				
				// POST results to REST API.
				const saveResponse = await saveScanResults(page.id, violations);
				addLog(`Results stored for: ${page.title}`, 'success');

				// Update local cache details.
				const idx = scannableItems.findIndex(i => i.id === page.id);
				if (idx !== -1) {
					scannableItems[idx].last_scan = new Date().toISOString().replace('T', ' ').slice(0, 19);
				}
			} catch (err) {
				console.error(err);
				addLog(`Failed to scan: ${page.title}. Error: ${err.message}`, 'error');
			}
		}

		// Finish flow.
		isScanning = false;
		statusBadge.className = 'sac-badge sac-badge-complete';
		statusBadge.textContent = 'Completed';
		currentUrlDisplay.textContent = 'Scan sequence finished.';
		addLog(`Queue complete! All saved results processed.`, 'success');

		fetchContent(); // Refresh local variables and content state.
	}

	/**
	 * Scans a single page by injecting axe-core into an iframe.
	 */
	function scanSinglePage(page) {
		return new Promise((resolve, reject) => {
			if (!axeSource) {
				return reject(new Error('Axe-core rules engine source is empty. Reload page.'));
			}

			// Clean old iframes just in case.
			iframeContainer.innerHTML = '';

			const iframe = document.createElement('iframe');
			iframe.src = addQueryParam(page.url, 'sac_scan', '1'); // Add cache buster/flag.
			iframe.style.width = '1280px';
			iframe.style.height = '800px';

			// Set a watchdog timeout of 45 seconds (page load + settle + axe.run).
			const watchdog = setTimeout(() => {
				cleanupIframe();
				reject(new Error('Page load timeout (45s)'));
			}, 45000);

			function cleanupIframe() {
				clearTimeout(watchdog);
				iframe.removeEventListener('load', onLoad);
				iframe.remove();
			}

			async function onLoad() {
				try {
					// Check if same-origin is accessible (CSP or X-Frame-Options block check).
					let iframeDoc = null;
					try {
						iframeDoc = iframe.contentDocument || iframe.contentWindow.document;
					} catch (e) {
						// Access to document throws CORS error if blocked by CSP or framed cross-origin.
					}

					if (!iframeDoc) {
						cleanupIframe();
						return reject(new Error('Access blocked by X-Frame-Options or Content Security Policy (CSP) headers.'));
					}

					addLog(`Page loaded. Waiting for JavaScript render settle...`, 'info');

					// Settle delay.
					await waitForSettle(iframeDoc);

					addLog(`Injecting axe-core into page...`, 'info');

					// Inject script.
					const scriptEl = iframeDoc.createElement('script');
					scriptEl.textContent = axeSource;
					iframeDoc.head.appendChild(scriptEl);

					if (!iframe.contentWindow.axe) {
						cleanupIframe();
						return reject(new Error('Axe rules engine failed injection.'));
					}

					addLog(`Analyzing page accessibility rules...`, 'info');

					// Run Axe. Exclude WordPress native elements.
					iframe.contentWindow.axe.run({
						include: [['html']],
						exclude: [['#wpadminbar'], ['[id^="wp-admin-"]'], ['[id^="wpadminbar"]'], ['#wp-skip-link']]
					}, {
						runOnly: {
							type: 'tag',
							values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22a', 'wcag22aa', 'best-practice']
						}
					})
					.then(results => {
						const flattened = flattenAxeResults(results);
						cleanupIframe();
						resolve(flattened);
					})
					.catch(err => {
						cleanupIframe();
						reject(err);
					});

				} catch (e) {
					cleanupIframe();
					reject(e);
				}
			}

			iframe.addEventListener('load', onLoad);
			iframeContainer.appendChild(iframe);
		});
	}

	/**
	 * Waits for dynamic scripts/content to settle inside iframe.
	 */
	function waitForSettle(iframeDoc, minDelay = 800, idleThreshold = 400, maxWait = 3000) {
		return new Promise(resolve => {
			const start = Date.now();
			let lastMutation = Date.now();
			
			const observer = new MutationObserver(() => {
				lastMutation = Date.now();
			});

			if (iframeDoc.body) {
				observer.observe(iframeDoc.body, { childList: true, subtree: true });
			}
			
			const check = () => {
				const elapsed = Date.now() - start;
				const idle = Date.now() - lastMutation;
				if ((elapsed >= minDelay && idle >= idleThreshold) || elapsed >= maxWait) {
					observer.disconnect();
					resolve();
				} else {
					setTimeout(check, 200);
				}
			};
			setTimeout(check, minDelay);
		});
	}

	/**
	 * Flattens axe-core results array.
	 */
	function flattenAxeResults(axeResults) {
		const violations = [];
		if (!axeResults || !axeResults.violations) {
			return violations;
		}

		for (const rule of axeResults.violations) {
			for (const node of rule.nodes) {
				const selector = node.target.join(' ');

				// Skip false positive duplicate main landmark warnings on core WordPress skip-link targets.
				if (rule.id === 'landmark-no-duplicate-main' && selector.includes('wp--skip-link--target')) {
					continue;
				}

				violations.push({
					rule_id: rule.id,
					impact: node.impact || rule.impact || 'minor',
					wcag_tags: rule.tags ? rule.tags.filter(t => t.startsWith('wcag') || t.startsWith('best-practice')) : [],
					help_text: rule.help,
					help_url: rule.helpUrl,
					selector: selector,
					html_snippet: node.html
				});
			}
		}
		return violations;
	}

	/**
	 * Save scan violations via POST API.
	 */
	function saveScanResults(postId, violations) {
		return fetch(sacData.results_endpoint, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': sacData.nonce
			},
			body: JSON.stringify({
				post_id: postId,
				violations: violations
			})
		})
		.then(res => {
			if (!res.ok) throw new Error('API return save failure: ' + res.status);
			return res.json();
		});
	}

	/**
	 * Runs scan on a single row item.
	 */
	function runSingleRowScan(item) {
		const row = document.querySelector(`.sac-btn-rescan[data-post="${item.id}"]`).closest('tr');
		const rescanBtn = row.querySelector('.sac-btn-rescan');
		
		rescanBtn.disabled = true;
		rescanBtn.textContent = 'Scanning...';
		
		addLog(`Starting quick re-scan on: ${item.title}...`, 'info');

		scanSinglePage(item)
			.then(violations => {
				return saveScanResults(item.id, violations);
			})
			.then(() => {
				addLog(`Re-scan completed for: ${item.title}`, 'success');
				fetchContent();
			})
			.catch(err => {
				console.error(err);
				addLog(`Re-scan failed for: ${item.title}. Error: ${err.message}`, 'error');
				alert(`Failed to scan page: ${err.message}`);
				rescanBtn.disabled = false;
				rescanBtn.textContent = 'Re-scan';
			});
	}

	/**
	 * Renders the main results table.
	 */
	function renderResultsTable() {
		// Filter items that have scan timestamps or results.
		const scannedItems = scannableItems.filter(item => item.last_scan !== null);

		if (scannedItems.length === 0) {
			resultsTbody.innerHTML = `
				<tr>
					<td colspan="10" class="sac-no-results">No scan results stored yet. Select pages above and run a scan.</td>
				</tr>
			`;
			return;
		}

		let html = '';
		scannedItems.forEach(item => {
			html += `
				<tr id="sac-row-${item.id}">
					<td class="sac-expand-column sac-center">
						<button class="sac-expand-toggle" data-post="${item.id}" title="Toggle Details">
							<span class="dashicons dashicons-arrow-right-alt2"></span>
						</button>
					</td>
					<td class="column-title column-primary">
						<strong><a class="row-title" href="${item.url}" target="_blank">${escapeHtml(item.title)}</a></strong>
					</td>
					<td class="column-type">${escapeHtml(capitalizeFirst(item.type))}</td>
					<td class="column-severity sac-center" id="sac-crit-${item.id}"><span class="sac-sev-badge sac-critical zero">0</span></td>
					<td class="column-severity sac-center" id="sac-ser-${item.id}"><span class="sac-sev-badge sac-serious zero">0</span></td>
					<td class="column-severity sac-center" id="sac-mod-${item.id}"><span class="sac-sev-badge sac-moderate zero">0</span></td>
					<td class="column-severity sac-center" id="sac-min-${item.id}"><span class="sac-sev-badge sac-minor zero">0</span></td>
					<td class="column-total sac-center" id="sac-total-${item.id}"><span class="sac-total-badge zero">0</span></td>
					<td class="column-last-scan">${formatDate(item.last_scan)}</td>
					<td class="column-actions">
						<div class="row-actions" style="position:static; padding:0; display:flex; gap:6px;">
							<button class="sac-btn-action sac-btn-rescan" data-post="${item.id}">Re-scan</button>
							<a href="${item.url}" target="_blank" class="sac-btn-action sac-btn-view">View Overlay</a>
						</div>
					</td>
				</tr>
				<tr class="sac-details-row sac-hidden" id="sac-details-row-${item.id}">
					<td colspan="10">
						<div class="sac-details-container" id="sac-details-container-${item.id}">
							<div class="sac-loading-text">Loading detailed violation list...</div>
						</div>
					</td>
				</tr>
			`;

			// Fetch and update summary counts dynamically.
			fetchSummaryCounts(item.id);
		});

		resultsTbody.innerHTML = html;
	}

	/**
	 * Fetches stored summary metrics from the GET endpoint.
	 */
	function fetchSummaryCounts(postId) {
		fetch(`${sacData.rest_url}results/${postId}`, {
			headers: { 'X-WP-Nonce': sacData.nonce }
		})
		.then(res => res.json())
		.then(data => {
			if (data && data.summary) {
				updateSummaryUI(postId, data.summary);
			}
		})
		.catch(err => console.error('Failed to get summary counts for ' + postId, err));
	}

	/**
	 * Updates the row summary badges.
	 */
	function updateSummaryUI(postId, summary) {
		const critical = summary.critical || 0;
		const serious = summary.serious || 0;
		const moderate = summary.moderate || 0;
		const minor = summary.minor || 0;
		const total = critical + serious + moderate + minor;

		const cBadge = document.querySelector(`#sac-crit-${postId} .sac-sev-badge`);
		const sBadge = document.querySelector(`#sac-ser-${postId} .sac-sev-badge`);
		const mBadge = document.querySelector(`#sac-mod-${postId} .sac-sev-badge`);
		const nBadge = document.querySelector(`#sac-min-${postId} .sac-sev-badge`);
		const tBadge = document.querySelector(`#sac-total-${postId} .sac-total-badge`);

		if (cBadge) {
			cBadge.textContent = critical;
			if (critical > 0) cBadge.classList.remove('zero');
		}
		if (sBadge) {
			sBadge.textContent = serious;
			if (serious > 0) sBadge.classList.remove('zero');
		}
		if (mBadge) {
			mBadge.textContent = moderate;
			if (moderate > 0) mBadge.classList.remove('zero');
		}
		if (nBadge) {
			nBadge.textContent = minor;
			if (minor > 0) nBadge.classList.remove('zero');
		}
		if (tBadge) {
			tBadge.textContent = total;
			if (total > 0) tBadge.classList.remove('zero');
		}
	}

	/**
	 * Loads details on sub-row expand.
	 */
	function loadRowDetails(postId, rowEl) {
		const container = document.getElementById(`sac-details-container-${postId}`);
		if (!container || container.dataset.loaded === '1') return;

		fetch(`${sacData.rest_url}results/${postId}`, {
			headers: { 'X-WP-Nonce': sacData.nonce }
		})
		.then(res => res.json())
		.then(data => {
			const violations = data.violations || [];
			if (violations.length === 0) {
				container.innerHTML = `<h4>Violations Report</h4><p>No violations saved for this page.</p>`;
				container.dataset.loaded = '1';
				return;
			}

			let html = `<h4>Violations List (${violations.length})</h4><div class="sac-violation-list">`;
			
			violations.forEach((v, idx) => {
				const tagsHtml = v.wcag_tags.map(tag => `<span class="wcag-tag">${escapeHtml(tag)}</span>`).join(' ');
				const fixUniqueId = `sac-fix-${postId}-${idx}`;

				html += `
					<div class="sac-violation-item" id="${escapeHtml(fixUniqueId)}-item">
						<div class="sac-violation-meta">
							<span class="sac-badge sac-badge-running sac-${escapeHtml(v.impact)}">${escapeHtml(v.impact)}</span>
							<span class="rule-id">${escapeHtml(v.rule_id)}</span>
							${tagsHtml}
						</div>
						<div class="sac-violation-description">${escapeHtml(v.help_text)}</div>
						
						<div class="sac-violation-code-title">CSS Selector</div>
						<div class="sac-violation-selector">${escapeHtml(v.selector)}</div>
						
						<div class="sac-violation-code-title">Offending HTML Snippet</div>
						<div class="sac-violation-snippet">${escapeHtml(v.html_snippet)}</div>

						<a href="${escapeHtml(v.help_url)}" target="_blank" class="sac-violation-link">
							Learn more on Deque University <span class="dashicons dashicons-external"></span>
						</a>

						${renderFixSection(v, postId, fixUniqueId)}
					</div>
				`;
			});

			html += `</div>`;
			container.innerHTML = html;
			container.dataset.loaded = '1';

			// Bind Apply buttons in this container.
			container.querySelectorAll('.sac-btn-apply').forEach(btn => {
				btn.addEventListener('click', handleApplyFix);
			});

			// Enable/disable Apply buttons based on textarea content.
			container.querySelectorAll('.sac-fix-textarea').forEach(textarea => {
				textarea.addEventListener('input', function() {
					const btn = this.closest('.sac-fix-input-row').querySelector('.sac-btn-apply');
					if (btn) btn.disabled = this.value.trim() === '';
				});
			});
		})
		.catch(err => {
			console.error(err);
			container.innerHTML = `<div class="sac-loading-text" style="color: #ef4444;">Failed to load violations details.</div>`;
		});
	}

	/**
	 * Renders the fix suggestion section for a single violation.
	 *
	 * @param {Object} v          The violation object.
	 * @param {number} postId     The post ID.
	 * @param {string} uniqueId   A unique DOM id prefix for this violation row.
	 * @returns {string} HTML string.
	 */
	function renderFixSection(v, postId, uniqueId) {
		const fixScope = v.fix_scope || 'no_suggestion_available';
		const fixStatus = v.fix_status || 'unfixed';

		// Already applied — show status badge.
		if (fixStatus === 'applied' || fixStatus === 'pending_rescan_confirmation') {
			return `
				<div class="sac-fix-section">
					<div class="sac-fix-applied-status">
						<span>✓ Fix applied</span>
						<span style="color:#64748b;font-weight:400;">—</span>
						<a class="sac-rescan-link" href="#" data-post="${postId}">Re-scan to confirm</a>
					</div>
				</div>
			`;
		}

		// Not editable — theme/template-sourced element.
		if (fixScope === 'not_editable') {
			return `
				<div class="sac-fix-section">
					<div class="sac-fix-not-editable-note">
						<span class="dashicons dashicons-info-outline" style="flex-shrink:0;margin-top:1px;"></span>
						<span>This element is not part of the page content (theme, template, or builder layout) and cannot be fixed here. Check your theme or template files.</span>
					</div>
				</div>
			`;
		}

		// No suggestion available and not content-sourced.
		if (fixScope === 'no_suggestion_available') {
			return '';
		}

		// content_sourced: show editable suggestion field.
		const confidence = v.fix_confidence || null;
		const suggestion = v.fix_suggestion || '';
		const isHighConfidence = confidence === 'high' || confidence === 'medium';

		const badgeHtml = confidence
			? `<span class="sac-fix-badge ${isHighConfidence ? 'sac-fix-badge-suggested' : 'sac-fix-badge-draft'}">
				${isHighConfidence ? '✓ Suggested' : '⚠ Draft guess — please review'}
			</span>`
			: '';

		const placeholder = suggestion
			? 'Edit suggestion before applying...'
			: 'No suggestion generated — enter a value manually...';

		const isMultiLine = v.rule_id === 'image-alt' || v.rule_id === 'link-name' || v.rule_id === 'button-name';

		const inputHtml = isMultiLine
			? `<textarea class="sac-fix-textarea" id="${escapeHtml(uniqueId)}-input" placeholder="${escapeHtml(placeholder)}" rows="2">${escapeHtml(suggestion)}</textarea>`
			: `<input type="text" class="sac-fix-textarea" id="${escapeHtml(uniqueId)}-input" placeholder="${escapeHtml(placeholder)}" value="${escapeHtml(suggestion)}" style="min-height:36px;">`;

		return `
			<div class="sac-fix-section">
				<p class="sac-fix-section-title">Suggested Fix</p>
				${badgeHtml}
				<div class="sac-fix-input-row">
					${inputHtml}
					<button
						type="button"
						class="sac-btn-apply"
						${suggestion ? '' : 'disabled'}
						data-post="${postId}"
						data-rule="${escapeHtml(v.rule_id)}"
						data-selector="${escapeHtml(v.selector)}"
						data-snippet="${escapeHtml(v.html_snippet)}"
						data-input-id="${escapeHtml(uniqueId)}-input"
						data-item-id="${escapeHtml(uniqueId)}-item"
					>
						Apply Fix
					</button>
				</div>
				<div class="sac-fix-error" id="${escapeHtml(uniqueId)}-error" style="display:none;"></div>
			</div>
		`;
	}

	/**
	 * Handles click on an Apply Fix button.
	 *
	 * @param {Event} e The click event.
	 */
	function handleApplyFix(e) {
		const btn = e.currentTarget;
		const postId = parseInt(btn.dataset.post, 10);
		const ruleId = btn.dataset.rule;
		const selector = btn.dataset.selector;
		const snippet = btn.dataset.snippet;
		const inputId = btn.dataset.inputId;
		const itemId = btn.dataset.itemId;

		const inputEl = document.getElementById(inputId);
		const errorEl = document.getElementById(inputId.replace('-input', '-error'));

		if (!inputEl) return;
		const approvedValue = (inputEl.value || inputEl.textContent || '').trim();
		if (!approvedValue) return;

		// Show loading state.
		btn.disabled = true;
		btn.textContent = 'Applying...';
		btn.classList.add('sac-apply-loading');
		if (errorEl) errorEl.style.display = 'none';

		fetch(sacData.apply_fix_endpoint, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': sacData.nonce
			},
			body: JSON.stringify({
				post_id: postId,
				rule_id: ruleId,
				selector: selector,
				html_snippet: snippet,
				approved_value: approvedValue
			})
		})
		.then(res => res.json())
		.then(data => {
			if (data.success) {
				// Replace the fix section with applied status.
				const itemEl = document.getElementById(itemId);
				const fixSection = itemEl ? itemEl.querySelector('.sac-fix-section') : null;
				if (fixSection) {
					const item = scannableItems.find(i => i.id === postId);
					const rescanHtml = item
						? `<a class="sac-rescan-link" href="${escapeHtml(item.url)}" target="_blank">View page</a> or <a class="sac-rescan-link" href="#" data-post="${postId}">Re-scan to confirm</a>`
						: '';
					fixSection.innerHTML = `
						<div class="sac-fix-applied-status">
							<span>✓ Fix applied</span>
							<span style="color:#64748b;font-weight:400;">—</span>
							${rescanHtml}
						</div>
					`;
					// Bind re-scan link.
					fixSection.querySelectorAll('[data-post]').forEach(link => {
						link.addEventListener('click', function(ev) {
							ev.preventDefault();
							const pid = parseInt(this.dataset.post, 10);
							const item = scannableItems.find(i => i.id === pid);
							if (item) runSingleRowScan(item);
						});
					});
				}
			} else {
				const msg = data.message || data.code || 'An error occurred.';
				btn.disabled = false;
				btn.textContent = 'Apply Fix';
				btn.classList.remove('sac-apply-loading');
				if (errorEl) {
					errorEl.textContent = msg;
					errorEl.style.display = 'block';
				}
			}
		})
		.catch(err => {
			console.error('Apply fix failed:', err);
			btn.disabled = false;
			btn.textContent = 'Apply Fix';
			btn.classList.remove('sac-apply-loading');
			if (errorEl) {
				errorEl.textContent = 'Network error. Please try again.';
				errorEl.style.display = 'block';
			}
		});
	}

	// UTILITY FUNCTIONS

	function updateProgressBar(current, total) {
		const pct = total > 0 ? Math.round((current / total) * 100) : 0;
		progressFill.style.width = `${pct}%`;
		progressText.textContent = `${current}/${total} pages`;
		progressPercent.textContent = `${pct}%`;
	}

	function addLog(message, type = 'info') {
		const entry = document.createElement('span');
		entry.className = `sac-log-entry sac-log-${type}`;
		entry.textContent = `[${new Date().toLocaleTimeString()}] ${message}`;
		logArea.appendChild(entry);
		logArea.scrollTop = logArea.scrollHeight;
	}

	function formatDate(mysqlDate) {
		if (!mysqlDate) return '';
		const t = mysqlDate.split(/[- :]/);
		const d = new Date(Date.UTC(t[0], t[1]-1, t[2], t[3], t[4], t[5]));
		return d.toLocaleString();
	}

	function escapeHtml(string) {
		const map = {
			'&': '&amp;',
			'<': '&lt;',
			'>': '&gt;',
			'"': '&quot;',
			"'": '&#039;'
		};
		return String(string).replace(/[&<>"']/g, function(m) { return map[m]; });
	}

	function capitalizeFirst(string) {
		return string.charAt(0).toUpperCase() + string.slice(1);
	}

	function addQueryParam(url, key, value) {
		const separator = url.indexOf('?') !== -1 ? '&' : '?';
		return url + separator + key + '=' + value;
	}

})();
