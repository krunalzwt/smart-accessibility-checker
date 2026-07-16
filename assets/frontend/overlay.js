/**
 * Smart Accessibility Checker — Front-End Overlay script
 */

(function() {
	'use strict';

	// Check if required localized data exists.
	if (typeof sacFrontendData === 'undefined') {
		return;
	}

	let isOverlayActive = false;
	let overlayContainer = null;
	let toggleButton = null;
	let controlPanel = null;
	let violationsData = [];
	let filteredViolations = [];
	
	let activeTooltip = null;
	let activePin = null;

	let currentIndex = -1;
	let activeFilters = new Set(['critical', 'serious', 'moderate', 'minor']);
	let arePinsVisible = true;
	let activeHighlightedElement = null;
	let throttledRepositionPins = null;

	// Initialize button on load.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	/**
	 * Setup floating toggle button.
	 */
	function init() {
		// Create the toggle button centered at the bottom.
		toggleButton = document.createElement('button');
		toggleButton.id = 'sac-toggle-btn';
		toggleButton.className = 'sac-btn-hidden';
		toggleButton.setAttribute('aria-label', 'Toggle Accessibility Checker Overlay');
		toggleButton.setAttribute('aria-pressed', 'false');

		// Custom accessibility SVG icon.
		toggleButton.innerHTML = `
			<svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor">
				<path d="M12 2c1.1 0 2 .9 2 2s-.9 2-2 2-2-.9-2-2 .9-2 2-2zm9 7h-6v13h-2v-6h-2v6H9V9H3V7h18v2z"/>
			</svg>
			<span class="sac-btn-label">A11y Checks</span>
		`;

		document.body.appendChild(toggleButton);

		// Slight delay to fade in button beautifully.
		setTimeout(() => {
			toggleButton.classList.remove('sac-btn-hidden');
		}, 300);

		// Bind event.
		toggleButton.addEventListener('click', activateOverlay);
	}

	/**
	 * Activates overlay, loads localized results, and mounts panel and pins.
	 */
	function activateOverlay() {
		if (isOverlayActive) return;

		toggleButton.classList.add('sac-btn-hidden');
		toggleButton.setAttribute('aria-pressed', 'true');
		isOverlayActive = true;

		// Create container for pins.
		overlayContainer = document.createElement('div');
		overlayContainer.id = 'sac-overlay-container';
		if (!arePinsVisible) {
			overlayContainer.classList.add('sac-pins-hidden');
		}
		document.body.appendChild(overlayContainer);

		// Global click listener to close tooltip.
		document.addEventListener('click', handleGlobalClick);
		document.addEventListener('keydown', handleGlobalKeydown);

		try {
			// Read violations directly from localized variable (JSON-encoded string)
			const rawViolations = sacFrontendData.violations;
			const violations = typeof rawViolations === 'string' ? JSON.parse(rawViolations) : (rawViolations || []);
			violationsData = violations;

			buildControlPanel();
			updateFilteredViolations();
			renderPins();
			
			// Reposition on scroll/resize (throttled).
			throttledRepositionPins = throttle(repositionPins, 80);
			window.addEventListener('scroll', throttledRepositionPins);
			window.addEventListener('resize', throttledRepositionPins);
		} catch (err) {
			console.error('Smart Accessibility Checker: Failed to load results.', err);
			showNotification('Error loading accessibility results.', 'error');
			deactivateOverlay();
		}
	}

	/**
	 * Deactivates overlay and cleans up elements.
	 */
	function deactivateOverlay() {
		isOverlayActive = false;
		currentIndex = -1;
		
		// Clean highlight and tooltip
		removeActiveHighlight();
		closeTooltip();

		// Remove event listeners
		document.removeEventListener('click', handleGlobalClick);
		document.removeEventListener('keydown', handleGlobalKeydown);
		if (throttledRepositionPins) {
			window.removeEventListener('scroll', throttledRepositionPins);
			window.removeEventListener('resize', throttledRepositionPins);
			throttledRepositionPins = null;
		}

		// Remove elements
		if (controlPanel) {
			controlPanel.classList.add('sac-panel-hidden');
			setTimeout(() => {
				if (controlPanel) {
					controlPanel.remove();
					controlPanel = null;
				}
			}, 400);
		}

		if (overlayContainer) {
			overlayContainer.remove();
			overlayContainer = null;
		}

		violationsData = [];
		filteredViolations = [];

		toggleButton.classList.remove('sac-btn-hidden');
		toggleButton.setAttribute('aria-pressed', 'false');
	}


	/**
	 * Builds the central control panel structure.
	 */
	function buildControlPanel() {
		controlPanel = document.createElement('div');
		controlPanel.id = 'sac-control-panel';
		controlPanel.className = 'sac-panel-hidden';

		// Count severities in all violations.
		const counts = { critical: 0, serious: 0, moderate: 0, minor: 0 };
		violationsData.forEach(v => {
			if (v.selector && !isCoreElement(v.selector)) {
				const impact = v.impact || 'minor';
				if (counts[impact] !== undefined) {
					counts[impact]++;
				}
			}
		});

		controlPanel.innerHTML = `
			<div class="sac-panel-main">
			<div class="sac-panel-header">
				<div class="sac-panel-left">
					<div class="sac-panel-logo">
						<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" style="margin-right: 4px;">
							<path d="M12 2c1.1 0 2 .9 2 2s-.9 2-2 2-2-.9-2-2 .9-2 2-2zm9 7h-6v13h-2v-6h-2v6H9V9H3V7h18v2z"/>
						</svg>
						<span>A11y Checks</span>
					</div>
					<button type="button" id="sac-toggle-pins-btn" class="sac-btn-secondary">
						<span class="dashicons ${arePinsVisible ? 'dashicons-visibility' : 'dashicons-hidden'}" style="font-size: 16px; width: 16px; height: 16px; line-height: 16px;"></span>
						<span id="sac-toggle-pins-text">${arePinsVisible ? 'Hide Pins' : 'Show Pins'}</span>
					</button>
				</div>
				
				<div class="sac-panel-center">
					<button type="button" id="sac-prev-btn" class="sac-nav-btn" disabled aria-label="Previous violation">&larr;</button>
					<span id="sac-nav-status">No issues found</span>
					<button type="button" id="sac-next-btn" class="sac-nav-btn" disabled aria-label="Next violation">&rarr;</button>
				</div>
			</div>
				
				<div class="sac-panel-right">
					<div class="sac-panel-filters">
						<button type="button" class="sac-filter-badge sac-badge-critical ${activeFilters.has('critical') ? 'active' : ''}" data-severity="critical" title="Toggle Critical Issues">
							Critical (${counts.critical})
						</button>
						<button type="button" class="sac-filter-badge sac-badge-serious ${activeFilters.has('serious') ? 'active' : ''}" data-severity="serious" title="Toggle Serious Issues">
							Serious (${counts.serious})
						</button>
						<button type="button" class="sac-filter-badge sac-badge-moderate ${activeFilters.has('moderate') ? 'active' : ''}" data-severity="moderate" title="Toggle Moderate Issues">
							Moderate (${counts.moderate})
						</button>
						<button type="button" class="sac-filter-badge sac-badge-minor ${activeFilters.has('minor') ? 'active' : ''}" data-severity="minor" title="Toggle Minor Issues">
							Minor (${counts.minor})
						</button>
					</div>
					<button type="button" id="sac-close-panel-btn" class="sac-btn-close" aria-label="Close panel">&times;</button>
				</div>
			</div>
		`;

		document.body.appendChild(controlPanel);

		// Event Listeners
		controlPanel.querySelector('#sac-close-panel-btn').addEventListener('click', deactivateOverlay);
		controlPanel.querySelector('#sac-prev-btn').addEventListener('click', navigatePrev);
		controlPanel.querySelector('#sac-next-btn').addEventListener('click', navigateNext);
		controlPanel.querySelector('#sac-toggle-pins-btn').addEventListener('click', togglePinsVisibility);

		// Filter badges event
		controlPanel.querySelectorAll('.sac-filter-badge').forEach(badge => {
			badge.addEventListener('click', function() {
				const severity = this.dataset.severity;
				if (activeFilters.has(severity)) {
					activeFilters.delete(severity);
					this.classList.remove('active');
				} else {
					activeFilters.add(severity);
					this.classList.add('active');
				}
				updateFilteredViolations();
				renderPins();
			});
		});

		// Fade in transition.
		setTimeout(() => {
			if (controlPanel) {
				controlPanel.classList.remove('sac-panel-hidden');
			}
		}, 50);
	}

	/**
	 * Helper to check if a selector belongs to core WordPress elements.
	 */
	function isCoreElement(selector) {
		return (
			selector.includes('#wpadminbar') ||
			selector.includes('#wp-skip-link') ||
			selector.includes('#wp--skip-link--target')
		);
	}

	/**
	 * Filters violations based on checked severity buttons and updates controls state.
	 */
	function updateFilteredViolations() {
		// Filter out core elements and match active filters
		filteredViolations = violationsData.filter(v => {
			if (!v.selector || isCoreElement(v.selector)) return false;
			return activeFilters.has(v.impact || 'minor');
		});

		const prevBtn = controlPanel.querySelector('#sac-prev-btn');
		const nextBtn = controlPanel.querySelector('#sac-next-btn');
		const statusText = controlPanel.querySelector('#sac-nav-status');

		if (filteredViolations.length === 0) {
			prevBtn.disabled = true;
			nextBtn.disabled = true;
			statusText.textContent = 'No issues match filters';
			currentIndex = -1;
			closeTooltip();
			removeActiveHighlight();
		} else {
			prevBtn.disabled = false;
			nextBtn.disabled = false;
			
			// Adjust current index if it falls out of range.
			if (currentIndex >= filteredViolations.length) {
				currentIndex = filteredViolations.length - 1;
			}
			
			if (currentIndex === -1) {
				statusText.textContent = `${filteredViolations.length} issue${filteredViolations.length > 1 ? 's' : ''} found`;
				closeTooltip();
				removeActiveHighlight();
			} else {
				statusText.textContent = `Issue ${currentIndex + 1} of ${filteredViolations.length}`;
				navigateToViolation(currentIndex, false); // Update highlight & tooltip position
			}
		}
	}

	/**
	 * Renders pins for currently filtered violations.
	 */
	function renderPins() {
		if (!overlayContainer) return;
		
		// Backup active pin index so we can re-find it after redraw.
		const oldIndex = currentIndex;
		
		// Clear existing tooltips if the active pin gets filtered out.
		if (currentIndex !== -1 && filteredViolations.length > 0) {
			const activeViolation = filteredViolations[currentIndex];
			if (!activeViolation) {
				closeTooltip();
				removeActiveHighlight();
				currentIndex = -1;
			}
		} else {
			closeTooltip();
			removeActiveHighlight();
			currentIndex = -1;
		}

		overlayContainer.innerHTML = '';
		const positionCounts = {};
		
		filteredViolations.forEach((v, vIdx) => {
			try {
				const targets = document.querySelectorAll(v.selector);
				if (targets.length === 0) return;

				targets.forEach(target => {
					let rect = target.getBoundingClientRect();
					const isInvisible = (rect.width === 0 && rect.height === 0) || 
										target.tagName === 'META' || 
										target.tagName === 'TITLE' || 
										target.tagName === 'HTML' || 
										target.tagName === 'HEAD';

					if (isInvisible) {
						rect = {
							top: 15,
							left: 15,
							width: 0,
							height: 0,
							bottom: 15,
							right: 15,
							x: 15,
							y: 15
						};
					}

					// Create Pin.
					const pin = document.createElement('button');
					pin.className = `sac-overlay-pin sac-pin-${v.impact}`;
					if (currentIndex === vIdx) {
						pin.classList.add('focused');
					}
					pin.textContent = vIdx + 1;
					pin.tabIndex = 0;
					pin.setAttribute('aria-label', `Violation ${vIdx + 1}: ${v.help_text}`);
					
					// Store selector and reference index
					pin.dataset.violationIdx = vIdx;
					pin.dataset.selector = v.selector;
					
					// Position Pin.
					positionPin(pin, rect, positionCounts);

					overlayContainer.appendChild(pin);

					// Click on pin selects it in the control panel and shows tooltip
					pin.addEventListener('click', function(e) {
						e.stopPropagation();
						currentIndex = parseInt(this.dataset.violationIdx, 10);
						navigateToViolation(currentIndex, true);
					});
				});
			} catch (e) {
				console.error('Invalid selector: ' + v.selector, e);
			}
		});

		// Restore active tooltip if needed.
		if (currentIndex !== -1) {
			const pin = overlayContainer.querySelector(`.sac-overlay-pin[data-violation-idx="${currentIndex}"]`);
			if (pin) {
				openTooltip(pin, filteredViolations[currentIndex]);
			}
		}
	}

	/**
	 * Positions a single pin on top-right of target with offset.
	 */
	function positionPin(pin, rect, positionCounts) {
		const top = rect.top + window.scrollY;
		const left = rect.left + window.scrollX;
		const posKey = `${Math.round(left)}-${Math.round(top)}`;

		if (!positionCounts[posKey]) {
			positionCounts[posKey] = 0;
		}

		const offset = positionCounts[posKey] * 28;
		positionCounts[posKey]++;

		pin.style.top = `${top}px`;
		pin.style.left = `${left + offset}px`;
	}

	/**
	 * Recalculates position of all pins and active tooltip on scroll/resize.
	 */
	function repositionPins() {
		if (!isOverlayActive || !overlayContainer) return;

		const positionCounts = {};
		const pins = overlayContainer.querySelectorAll('.sac-overlay-pin');

		pins.forEach(pin => {
			const selector = pin.dataset.selector;
			try {
				const target = document.querySelector(selector);
				if (target) {
					let rect = target.getBoundingClientRect();
					const isInvisible = (rect.width === 0 && rect.height === 0) || 
										target.tagName === 'META' || 
										target.tagName === 'TITLE' || 
										target.tagName === 'HTML' || 
										target.tagName === 'HEAD';

					if (isInvisible) {
						rect = {
							top: 15,
							left: 15,
							width: 0,
							height: 0,
							bottom: 15,
							right: 15,
							x: 15,
							y: 15
						};
					}

					pin.style.display = 'flex';
					positionPin(pin, rect, positionCounts);
				} else {
					pin.style.display = 'none';
				}
			} catch (e) {
				pin.style.display = 'none';
			}
		});

		// Reposition active tooltip.
		if (activeTooltip && activePin) {
			positionTooltip(activeTooltip, activePin);
		}
	}

	/**
	 * Navigates to a specific violation index, highlighting the element and drawing details.
	 */
	function navigateToViolation(index, shouldScroll = true) {
		if (index < 0 || index >= filteredViolations.length) return;

		const statusText = controlPanel.querySelector('#sac-nav-status');
		statusText.textContent = `Issue ${index + 1} of ${filteredViolations.length}`;

		const violation = filteredViolations[index];

		// Sync Focused Pin Class
		const pins = overlayContainer.querySelectorAll('.sac-overlay-pin');
		let activePinElement = null;
		
		pins.forEach(pin => {
			if (parseInt(pin.dataset.violationIdx, 10) === index) {
				pin.classList.add('focused');
				activePinElement = pin;
			} else {
				pin.classList.remove('focused');
			}
		});

		// Remove old highlight and add new one
		removeActiveHighlight();
		try {
			const target = document.querySelector(violation.selector);
			if (target) {
				const rect = target.getBoundingClientRect();
				const isInvisible = (rect.width === 0 && rect.height === 0) || 
									target.tagName === 'META' || 
									target.tagName === 'TITLE' || 
									target.tagName === 'HTML' || 
									target.tagName === 'HEAD';

				if (isInvisible) {
					if (shouldScroll) {
						window.scrollTo({ top: 0, behavior: 'smooth' });
					}
				} else {
					activeHighlightedElement = target;
					target.classList.add('sac-target-highlight');
					
					if (shouldScroll) {
						target.scrollIntoView({ behavior: 'smooth', block: 'center' });
					}
				}
			}
		} catch (e) {
			console.error('Failed to focus element', e);
		}

		// Open standard floating tooltip popover.
		if (activePinElement) {
			openTooltip(activePinElement, violation);
		} else {
			closeTooltip();
		}
	}

	/**
	 * Opens detailed tooltip popover next to a clicked or navigated pin.
	 */
	function openTooltip(pin, violation) {
		closeTooltip();

		activePin = pin;
		pin.classList.add('focused');

		// Create Tooltip.
		activeTooltip = document.createElement('div');
		activeTooltip.className = `sac-overlay-tooltip sac-border-${violation.impact}`;
		activeTooltip.setAttribute('role', 'dialog');
		activeTooltip.setAttribute('aria-label', 'Violation Detail');

		const tagsHtml = violation.wcag_tags.map(tag => `<span class="sac-drawer-tag">${escapeHtml(tag)}</span>`).join(' ');

		activeTooltip.innerHTML = `
			<div class="sac-tooltip-header">
				<span class="sac-tooltip-severity sac-sev-${violation.impact}">${escapeHtml(violation.impact)}</span>
				<span class="sac-tooltip-rule">${escapeHtml(violation.rule_id)}</span>
				<button type="button" class="sac-tooltip-close" aria-label="Close details">&times;</button>
			</div>
			<div class="sac-tooltip-body">
				<p class="sac-tooltip-desc">${escapeHtml(violation.help_text)}</p>
				
				<div class="sac-tooltip-title">Selector</div>
				<pre class="sac-tooltip-code">${escapeHtml(violation.selector)}</pre>
				
				<div class="sac-tooltip-title">HTML Snippet</div>
				<pre class="sac-tooltip-code snippet">${escapeHtml(violation.html_snippet)}</pre>

				<a href="${escapeHtml(violation.help_url)}" target="_blank" class="sac-tooltip-link">
					Review Deque University Docs
					<svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" style="vertical-align: middle; margin-left: 2px;">
						<path d="M19 19H5V5h7V3H5c-1.11 0-2 .9-2 2v14c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2v-7h-2v7zM14 3v2h3.59l-9.83 9.83 1.41 1.41L19 6.41V10h2V3h-7z"/>
					</svg>
				</a>
				${(violation.fix_scope === 'content_sourced' && violation.fix_suggestion)
					? `<div style="margin-top:12px;padding:8px 10px;background:rgba(79,70,229,0.1);border:1px solid rgba(79,70,229,0.25);border-radius:6px;font-size:0.8rem;color:#a5b4fc;line-height:1.4;">
						<strong style="color:#e2e8f0;display:block;margin-bottom:3px;font-size:0.75rem;text-transform:uppercase;letter-spacing:0.05em;">Suggested Fix</strong>
						<code>${escapeHtml(violation.fix_suggestion)}</code>
					  </div>`
					: ''}
				${(violation.fix_scope === 'not_editable')
					? `<div style="margin-top:12px;padding:8px 10px;background:rgba(148,163,184,0.06);border:1px solid rgba(148,163,184,0.15);border-radius:6px;font-size:0.78rem;color:#94a3b8;line-height:1.4;">
						💡 Template-sourced: check theme files.
					  </div>`
					: ''}
				${(violation.fix_status === 'applied' || violation.fix_status === 'pending_rescan_confirmation')
					? `<div style="margin-top:10px;padding:6px 10px;background:rgba(16,185,129,0.1);border:1px solid rgba(16,185,129,0.25);border-radius:6px;font-size:0.78rem;color:#34d399;display:flex;align-items:center;gap:6px;">
						✓ Fix applied — re-scan to confirm
					</div>`
					: ''}
			</div>
		`;

		overlayContainer.appendChild(activeTooltip);

		// Close button inside tooltip action.
		activeTooltip.querySelector('.sac-tooltip-close').addEventListener('click', function(e) {
			e.stopPropagation();
			closeTooltip();
			removeActiveHighlight();
			
			// De-select active index status
			currentIndex = -1;
			const statusText = controlPanel.querySelector('#sac-nav-status');
			statusText.textContent = `${filteredViolations.length} issue${filteredViolations.length > 1 ? 's' : ''} found`;
			
			const pins = overlayContainer.querySelectorAll('.sac-overlay-pin');
			pins.forEach(p => p.classList.remove('focused'));
		});

		// Position Tooltip.
		positionTooltip(activeTooltip, pin);
	}

	/**
	 * Positions the tooltip relative to its pin (checking viewport overflows).
	 */
	function positionTooltip(tooltip, pin) {
		const pinRect = pin.getBoundingClientRect();
		const tooltipRect = tooltip.getBoundingClientRect();

		// Get control panel top to avoid overlap
		let panelTop = window.innerHeight;
		if (controlPanel && !controlPanel.classList.contains('sac-panel-hidden')) {
			const panelRect = controlPanel.getBoundingClientRect();
			panelTop = panelRect.top;
		}

		// Calculate top (default below pin).
		let top = pinRect.bottom + window.scrollY + 8;
		let tooltipViewportBottom = pinRect.bottom + tooltipRect.height + 8;

		// If tooltip overflows bottom of viewport OR overlaps the control panel, show above pin.
		if (tooltipViewportBottom + 16 > panelTop) {
			top = pinRect.top + window.scrollY - tooltipRect.height - 8;
			
			// If it now overflows the top of the viewport, try to fit it.
			const tooltipViewportTop = pinRect.top - tooltipRect.height - 8;
			if (tooltipViewportTop < 15) {
				// Choose whichever side has more space or adjust to fit nicely
				if (panelTop - pinRect.bottom > tooltipRect.height + 24) {
					// There's enough room below the pin
					top = pinRect.bottom + window.scrollY + 8;
				} else if (pinRect.top > tooltipRect.height + 24) {
					// There's enough room above the pin
					top = pinRect.top + window.scrollY - tooltipRect.height - 8;
				} else {
					// Position it exactly 16px above the toolbar to prevent overlap (it will overlay the pin)
					top = panelTop + window.scrollY - tooltipRect.height - 16;
				}
			}
		}

		// Calculate left.
		let left = pinRect.left + window.scrollX - (tooltipRect.width / 2) + (pinRect.width / 2);
		
		// Constrain to horizontal viewport.
		const margin = 15;
		if (left < window.scrollX + margin) {
			left = window.scrollX + margin;
		} else if (left + tooltipRect.width > window.scrollX + window.innerWidth - margin) {
			left = window.scrollX + window.innerWidth - tooltipRect.width - margin;
		}

		tooltip.style.top = `${top}px`;
		tooltip.style.left = `${left}px`;
	}

	/**
	 * Closes current active tooltip.
	 */
	function closeTooltip() {
		if (activeTooltip) {
			activeTooltip.remove();
			activeTooltip = null;
		}
		if (activePin) {
			activePin.classList.remove('focused');
			activePin = null;
		}
	}

	/**
	 * Removes the pulsing outline highlight on the page target.
	 */
	function removeActiveHighlight() {
		if (activeHighlightedElement) {
			activeHighlightedElement.classList.remove('sac-target-highlight');
			activeHighlightedElement = null;
		}
	}

	/**
	 * Cycles to the previous violation.
	 */
	function navigatePrev() {
		if (filteredViolations.length === 0) return;
		if (currentIndex <= 0) {
			currentIndex = filteredViolations.length - 1;
		} else {
			currentIndex--;
		}
		navigateToViolation(currentIndex, true);
	}

	/**
	 * Cycles to the next violation.
	 */
	function navigateNext() {
		if (filteredViolations.length === 0) return;
		if (currentIndex === -1 || currentIndex >= filteredViolations.length - 1) {
			currentIndex = 0;
		} else {
			currentIndex++;
		}
		navigateToViolation(currentIndex, true);
	}

	/**
	 * Toggles visibility of pins on the page.
	 */
	function togglePinsVisibility() {
		arePinsVisible = !arePinsVisible;
		const icon = controlPanel.querySelector('#sac-toggle-pins-btn span.dashicons');
		const text = controlPanel.querySelector('#sac-toggle-pins-text');

		if (arePinsVisible) {
			overlayContainer.classList.remove('sac-pins-hidden');
			icon.className = 'dashicons dashicons-visibility';
			text.textContent = 'Hide Pins';
			
			// Restore active tooltip if an index was selected
			if (currentIndex !== -1 && filteredViolations[currentIndex]) {
				const pin = overlayContainer.querySelector(`.sac-overlay-pin[data-violation-idx="${currentIndex}"]`);
				if (pin) {
					openTooltip(pin, filteredViolations[currentIndex]);
				}
			}
		} else {
			overlayContainer.classList.add('sac-pins-hidden');
			icon.className = 'dashicons dashicons-hidden';
			text.textContent = 'Show Pins';
			closeTooltip();
		}
	}

	/**
	 * Closes tooltip on clicking outside.
	 */
	function handleGlobalClick(e) {
		if (!isOverlayActive) return;

		// Check if click was inside control panel, pin, or tooltip.
		if (e.target.closest('#sac-control-panel') || e.target.closest('.sac-overlay-pin') || e.target.closest('.sac-overlay-tooltip')) {
			return;
		}

		closeTooltip();
		removeActiveHighlight();
		
		// Reset current index
		if (filteredViolations.length > 0) {
			currentIndex = -1;
			const statusText = controlPanel.querySelector('#sac-nav-status');
			statusText.textContent = `${filteredViolations.length} issue${filteredViolations.length > 1 ? 's' : ''} found`;
		}
	}

	/**
	 * Closes tooltip on Escape press.
	 */
	function handleGlobalKeydown(e) {
		if (e.key === 'Escape') {
			closeTooltip();
			removeActiveHighlight();
			
			if (filteredViolations.length > 0) {
				currentIndex = -1;
				const statusText = controlPanel.querySelector('#sac-nav-status');
				statusText.textContent = `${filteredViolations.length} issue${filteredViolations.length > 1 ? 's' : ''} found`;
			}
		}
	}

	/**
	 * Shows temporary notifications.
	 */
	function showNotification(message, type = 'success') {
		const toast = document.createElement('div');
		toast.className = `sac-toast sac-toast-${type}`;
		toast.textContent = message;
		document.body.appendChild(toast);

		setTimeout(() => {
			toast.classList.add('show');
		}, 100);

		setTimeout(() => {
			toast.classList.remove('show');
			setTimeout(() => toast.remove(), 300);
		}, 3500);
	}

	/**
	 * Escapes text for safe HTML output.
	 */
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

	/**
	 * Helper for throttling scroll/resize listeners.
	 */
	function throttle(func, limit) {
		let inThrottle;
		return function() {
			const args = arguments;
			const context = this;
			if (!inThrottle) {
				func.apply(context, args);
				inThrottle = true;
				setTimeout(() => inThrottle = false, limit);
			}
		};
	}

})();
