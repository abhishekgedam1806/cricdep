/**
 * CricketPro - Centralized Cricket Ground Management & Smart Search Engine
 * Standardized across Match Creation, Tournaments, Fixtures & Admin
 */

(function (window) {
    'use strict';

    const GroundManager = {
        debounceTimer: null,
        activeAutocomplete: null,

        /**
         * Initialize smart autocomplete on an input element
         * @param {Object} options
         *   - inputId: string (ID of the text input)
         *   - hiddenId: string (ID of hidden input for ground_id)
         *   - badgeContainerId: string (ID of element to show selected ground badge)
         *   - cityInputId: string (Optional ID of city input to filter by or prefill)
         *   - onSelect: function(ground) callback
         */
        initAutocomplete: function (options) {
            const input = document.getElementById(options.inputId);
            const hidden = options.hiddenId ? document.getElementById(options.hiddenId) : null;
            if (!input) return;

            // Mark as ground-search initialized
            input.setAttribute('autocomplete', 'off');
            input.classList.add('cric-ground-autocomplete-input');

            // Wrap in relative container if not already
            let wrapper = input.parentElement;
            if (!wrapper.classList.contains('ground-search-wrapper')) {
                wrapper.classList.add('ground-search-wrapper');
                wrapper.style.position = 'relative';
            }

            // Create dropdown menu container
            let dropdown = wrapper.querySelector('.ground-autocomplete-dropdown');
            if (!dropdown) {
                dropdown = document.createElement('div');
                dropdown.className = 'ground-autocomplete-dropdown shadow-lg';
                dropdown.style.cssText = `
                    position: absolute;
                    top: 100%;
                    left: 0;
                    right: 0;
                    background: #ffffff;
                    border: 1px solid #E2E8F0;
                    border-radius: 12px;
                    margin-top: 4px;
                    max-height: 280px;
                    overflow-y: auto;
                    z-index: 1050;
                    display: none;
                    box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
                `;
                wrapper.appendChild(dropdown);
            }

            // Input listener with debouncing (250ms)
            input.addEventListener('input', (e) => {
                const query = e.target.value.trim();
                clearTimeout(this.debounceTimer);
                
                // If user edits text manually, clear previous ground_id
                if (hidden) hidden.value = '';
                this.updateSelectedBadge(options, null);

                this.debounceTimer = setTimeout(() => {
                    this.fetchAndRenderSuggestions(query, dropdown, options);
                }, 250);
            });

            // Focus listener - show suggestions immediately if user clicks
            input.addEventListener('focus', () => {
                const query = input.value.trim();
                this.fetchAndRenderSuggestions(query, dropdown, options);
            });

            // Close dropdown when clicking outside
            document.addEventListener('click', (e) => {
                if (!wrapper.contains(e.target)) {
                    dropdown.style.display = 'none';
                }
            });
        },

        /**
         * Fetch suggestions from central database and render CricHeroes-style list
         */
        fetchAndRenderSuggestions: function (query, dropdown, options) {
            dropdown.innerHTML = `
                <div class="p-3 text-center text-muted small">
                    <i class="fas fa-circle-notch fa-spin me-2 text-success"></i> Searching centralized ground database...
                </div>
            `;
            dropdown.style.display = 'block';

            let url = `app/api.php?action=search_grounds&q=${encodeURIComponent(query)}&limit=15`;
            fetch(url)
                .then(res => res.json())
                .then(res => {
                    if (res.status === 'success') {
                        this.renderDropdownItems(res.data || [], query, dropdown, options);
                    } else {
                        dropdown.innerHTML = `<div class="p-3 text-danger small">${res.message || 'Error loading grounds'}</div>`;
                    }
                })
                .catch(err => {
                    console.error('Ground search error:', err);
                    dropdown.innerHTML = `<div class="p-3 text-muted small text-center">Unable to load grounds. Check connection.</div>`;
                });
        },

        /**
         * Render individual suggestion rows matching screenshot & stitch layout
         */
        renderDropdownItems: function (grounds, query, dropdown, options) {
            let html = '';

            if (grounds.length > 0) {
                html += `<div class="list-group list-group-flush border-0">`;
                grounds.forEach(g => {
                    const matchCount = parseInt(g.match_count || 0);
                    const matchBadge = matchCount > 0 
                        ? `<span class="badge rounded-pill bg-light text-success border fw-bold" style="font-size: 10px;">${matchCount} Matches</span>`
                        : `<span class="text-muted small" style="font-size: 11px;">0 Matches</span>`;

                    const subInfo = [g.area, g.city].filter(Boolean).join(' • ');

                    html += `
                        <button type="button" class="list-group-item list-group-item-action border-bottom px-3 py-2 d-flex align-items-center justify-content-between ground-item-row" data-ground-id="${g.id}" style="text-align: left; cursor: pointer;">
                            <div style="min-width: 0; flex: 1;">
                                <div class="fw-bold text-dark text-truncate" style="font-size: 13.5px;">${this.highlightMatch(g.name, query)}</div>
                                <div class="text-muted text-truncate" style="font-size: 11px;">
                                    ${subInfo ? `${subInfo}` : 'Cricket Ground'} ${g.pitch_type ? `• <span class="text-uppercase" style="font-size: 9.5px;">${g.pitch_type}</span>` : ''}
                                </div>
                            </div>
                            <div class="ms-2 flex-shrink-0 text-end">
                                ${matchBadge}
                            </div>
                        </button>
                    `;
                });
                html += `</div>`;
            } else {
                html += `
                    <div class="p-3 text-center text-muted small">
                        <i class="fas fa-location-dot mb-1 fs-4 text-secondary opacity-50"></i>
                        <div>No registered grounds found matching "<b>${query}</b>"</div>
                    </div>
                `;
            }

            // Always provide "+ Add New Ground" action at bottom of autocomplete list
            html += `
                <div class="p-2 bg-light border-top text-center">
                    <button type="button" class="btn btn-sm btn-outline-success rounded-pill px-3 py-1 fw-bold w-100 d-inline-flex align-items-center justify-content-center gap-1" onclick="GroundManager.openAddGroundModal('${this.escapeHtml(query)}', '${options.inputId}', '${options.hiddenId || ''}')">
                        <i class="fas fa-plus-circle"></i> <span>Add New Ground</span>
                    </button>
                </div>
            `;

            dropdown.innerHTML = html;

            // Bind click handlers to suggestion rows
            dropdown.querySelectorAll('.ground-item-row').forEach(row => {
                row.addEventListener('click', () => {
                    const groundId = row.getAttribute('data-ground-id');
                    const selected = grounds.find(g => g.id == groundId);
                    if (selected) {
                        this.selectGround(selected, options);
                        dropdown.style.display = 'none';
                    }
                });
            });
        },

        /**
         * Highlight matching query text safely
         */
        highlightMatch: function (text, query) {
            if (!query) return text;
            const escaped = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const regex = new RegExp(`(${escaped})`, 'gi');
            return text.replace(regex, '<mark class="bg-warning bg-opacity-25 px-1 rounded text-dark">$1</mark>');
        },

        escapeHtml: function (text) {
            return (text || '').replace(/'/g, "\\'").replace(/"/g, '&quot;');
        },

        /**
         * Select a ground and update form UI
         */
        selectGround: function (ground, options) {
            const input = document.getElementById(options.inputId);
            const hidden = options.hiddenId ? document.getElementById(options.hiddenId) : null;

            if (input) input.value = ground.name;
            if (hidden) hidden.value = ground.id;

            // Auto-fill city if cityInputId is provided
            if (options.cityInputId && ground.city) {
                const cityEl = document.getElementById(options.cityInputId);
                if (cityEl && !cityEl.value) cityEl.value = ground.city;
            }

            this.updateSelectedBadge(options, ground);

            if (typeof options.onSelect === 'function') {
                options.onSelect(ground);
            }
        },

        /**
         * Update badge showing match count and area below input (like screenshot)
         */
        updateSelectedBadge: function (options, ground) {
            let container = options.badgeContainerId ? document.getElementById(options.badgeContainerId) : null;
            if (!container) {
                const input = document.getElementById(options.inputId);
                if (!input) return;
                const wrapper = input.parentElement;
                container = wrapper.querySelector('.ground-selected-badge-box');
                if (!container) {
                    container = document.createElement('div');
                    container.className = 'ground-selected-badge-box mt-2';
                    wrapper.appendChild(container);
                }
            }

            if (!ground || !ground.id) {
                container.innerHTML = '';
                return;
            }

            const matchCount = parseInt(ground.match_count || 0);
            const locationTxt = [ground.area, ground.city].filter(Boolean).join(', ');

            container.innerHTML = `
                <div class="ground-selected-card animate-fade-in w-100" style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px; padding:6px 12px; min-height:36px; display:flex; align-items:center; justify-content:space-between; gap:10px; margin-top:6px;">
                    <div style="display:flex; align-items:center; gap:6px; min-width:0; flex:1; overflow:hidden;">
                        <i class="fas fa-circle-check text-success" style="font-size:12px; flex-shrink:0;"></i>
                        <span style="display:inline-flex; align-items:center; gap:4px; color:#334155; font-size:12px; font-weight:600; min-width:0; overflow:hidden;">
                            <i class="fas fa-location-dot text-success" style="font-size:11px; flex-shrink:0;"></i>
                            <span style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;" title="${locationTxt || ground.name}">${locationTxt || ground.name}</span>
                        </span>
                        ${ground.pitch_type ? `<span style="background:#FFFFFF; color:#64748B; border:1px solid #CBD5E1; font-size:9px; font-weight:700; padding:1px 6px; border-radius:4px; text-transform:uppercase; flex-shrink:0; margin-left:2px;">${ground.pitch_type}</span>` : ''}
                    </div>

                    <div style="flex-shrink:0; margin-left:8px;">
                        <a href="javascript:void(0)" onclick="GroundManager.clearSelection('${options.inputId}', '${options.hiddenId || ''}')" style="color:#DC2626; font-weight:700; font-size:11.5px; text-decoration:none; display:inline-flex; align-items:center; gap:4px; padding:2px 6px; border-radius:4px; background:rgba(220,38,38,0.06);">
                            <i class="fas fa-rotate" style="font-size:10px;"></i> Change
                        </a>
                    </div>
                </div>
            `;
        },

        clearSelection: function (inputId, hiddenId) {
            const input = document.getElementById(inputId);
            const hidden = hiddenId ? document.getElementById(hiddenId) : null;
            if (input) {
                input.value = '';
                input.focus();
            }
            if (hidden) hidden.value = '';
            this.updateSelectedBadge({ inputId, hiddenId }, null);
        },

        /**
         * Open modal to add a brand new ground into central database
         */
        openAddGroundModal: function (prefillName, targetInputId, targetHiddenId) {
            let modalEl = document.getElementById('cric-add-ground-modal');
            if (!modalEl) {
                this.injectAddGroundModal();
                modalEl = document.getElementById('cric-add-ground-modal');
            }

            // Set target inputs to update on successful creation
            modalEl.setAttribute('data-target-input', targetInputId || '');
            modalEl.setAttribute('data-target-hidden', targetHiddenId || '');

            // Pre-fill values
            const nameInput = document.getElementById('mod-ground-name');
            const cityInput = document.getElementById('mod-ground-city');
            const areaInput = document.getElementById('mod-ground-area');
            const dupAlert = document.getElementById('mod-ground-dup-warning');

            if (nameInput) nameInput.value = prefillName || '';
            if (cityInput && !cityInput.value) cityInput.value = 'Nagpur';
            if (areaInput) areaInput.value = '';
            if (dupAlert) dupAlert.classList.add('d-none');

            // Show bootstrap modal
            const bsModal = new bootstrap.Modal(modalEl);
            bsModal.show();
        },

        /**
         * Inject Add Ground Modal into DOM once
         */
        injectAddGroundModal: function () {
            if (document.getElementById('cric-add-ground-modal')) return;

            const modalHtml = `
            <div class="modal fade" id="cric-add-ground-modal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content rounded-4 border-0 shadow-2xl overflow-hidden">
                        <div class="modal-header text-white" style="background-color: #065F46;">
                            <div class="d-flex align-items-center gap-2">
                                <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-white bg-opacity-20" style="width: 32px; height: 32px;">
                                    <i class="fas fa-location-dot text-white"></i>
                                </span>
                                <h6 class="modal-title fw-bold text-white mb-0" style="font-size: 16px;">Add Cricket Ground</h6>
                            </div>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body p-4 bg-white">
                            <form id="cric-add-ground-form" onsubmit="event.preventDefault(); GroundManager.submitNewGround();">
                                <div id="mod-ground-dup-warning" class="alert alert-warning rounded-3 small py-2 px-3 mb-3 d-none">
                                    <div class="fw-bold mb-1"><i class="fas fa-triangle-exclamation me-1"></i> Similar Ground Found</div>
                                    <span id="mod-ground-dup-msg">An existing ground record was detected.</span>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label text-dark fw-bold small mb-1">Ground Name *</label>
                                    <input type="text" id="mod-ground-name" class="form-control rounded-3 py-2 fw-semibold" placeholder="e.g. SBCA Pratap Nagar" required oninput="GroundManager.checkDuplicateLive(this.value)">
                                </div>

                                <div class="row g-2 mb-3">
                                    <div class="col-7">
                                        <label class="form-label text-dark fw-bold small mb-1">Area / Locality *</label>
                                        <input type="text" id="mod-ground-area" class="form-control rounded-3 py-2" placeholder="e.g. Pratap Nagar" required>
                                    </div>
                                    <div class="col-5">
                                        <label class="form-label text-dark fw-bold small mb-1">City *</label>
                                        <input type="text" id="mod-ground-city" class="form-control rounded-3 py-2" value="Nagpur" required>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label text-dark fw-bold small mb-1">Full Address / Landmark (Optional)</label>
                                    <input type="text" id="mod-ground-address" class="form-control rounded-3 py-2 small" placeholder="e.g. Near Ring Road Water Tank">
                                </div>

                                <div class="row g-2 mb-4">
                                    <div class="col-6">
                                        <label class="form-label text-dark fw-bold small mb-1">Pitch Type</label>
                                        <select id="mod-ground-pitch" class="form-select rounded-3 py-2 small fw-semibold">
                                            <option value="Turf" selected>Turf Pitch</option>
                                            <option value="Cement">Cement Pitch</option>
                                            <option value="Matting">Matting Pitch</option>
                                            <option value="Astroturf">Astroturf</option>
                                            <option value="Rough">Rough / Mud</option>
                                        </select>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label text-dark fw-bold small mb-1">Facilities</label>
                                        <input type="text" id="mod-ground-facilities" class="form-control rounded-3 py-2 small" placeholder="e.g. Lights, Pavilion">
                                    </div>
                                </div>

                                <div class="d-flex gap-2 justify-content-end">
                                    <button type="button" class="btn btn-light rounded-pill px-3 py-2 fw-semibold" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" id="mod-ground-submit-btn" class="btn btn-success rounded-pill px-4 py-2 fw-bold d-inline-flex align-items-center gap-1 shadow-sm">
                                        <i class="fas fa-check"></i> <span>Save Ground</span>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>`;

            document.body.insertAdjacentHTML('beforeend', modalHtml);
        },

        /**
         * Live check for potential duplicate as user types name
         */
        checkDuplicateLive: function (name) {
            clearTimeout(this.dupCheckTimer);
            const warningEl = document.getElementById('mod-ground-dup-warning');
            const msgEl = document.getElementById('mod-ground-dup-msg');
            if (!warningEl || !msgEl) return;

            if (name.trim().length < 3) {
                warningEl.classList.add('d-none');
                return;
            }

            this.dupCheckTimer = setTimeout(() => {
                fetch(`app/api.php?action=search_grounds&q=${encodeURIComponent(name.trim())}&limit=3`)
                    .then(res => res.json())
                    .then(res => {
                        if (res.status === 'success' && res.data && res.data.length > 0) {
                            const exactOrClose = res.data[0];
                            const cleanA = name.toLowerCase().replace(/[^a-z0-9]/g, '');
                            const cleanB = exactOrClose.normalized_name || exactOrClose.name.toLowerCase().replace(/[^a-z0-9]/g, '');
                            if (cleanA === cleanB || cleanB.includes(cleanA) || cleanA.includes(cleanB)) {
                                msgEl.innerHTML = `Found existing ground: <b>${exactOrClose.name}</b> (${exactOrClose.area || exactOrClose.city}).`;
                                warningEl.classList.remove('d-none');
                                return;
                            }
                        }
                        warningEl.classList.add('d-none');
                    })
                    .catch(() => {});
            }, 300);
        },

        /**
         * Submit new ground to central backend database
         */
        submitNewGround: function () {
            const modalEl = document.getElementById('cric-add-ground-modal');
            const submitBtn = document.getElementById('mod-ground-submit-btn');

            const name = document.getElementById('mod-ground-name').value.trim();
            const area = document.getElementById('mod-ground-area').value.trim();
            const city = document.getElementById('mod-ground-city').value.trim();
            const address = document.getElementById('mod-ground-address').value.trim();
            const pitch_type = document.getElementById('mod-ground-pitch').value;
            const facilities = document.getElementById('mod-ground-facilities').value.trim();

            if (!name) return alert("Please enter ground name.");

            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = `<i class="fas fa-circle-notch fa-spin"></i> Saving...`;
            }

            const payload = { name, area, city, address, pitch_type, facilities };

            fetch('app/api.php?action=create_ground', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(res => res.json())
            .then(res => {
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = `<i class="fas fa-check"></i> Save Ground`;
                }

                if (res.status === 'success' || res.status === 'exists') {
                    const groundData = res.data || { id: res.ground_id, name, area, city };
                    
                    // Close modal
                    const bsModal = bootstrap.Modal.getInstance(modalEl);
                    if (bsModal) bsModal.hide();

                    // If existing, inform user gently
                    if (res.status === 'exists') {
                        alert(`Using existing registered ground: "${groundData.name}"`);
                    }

                    // Auto-select into target inputs
                    const targetInputId = modalEl.getAttribute('data-target-input');
                    const targetHiddenId = modalEl.getAttribute('data-target-hidden');
                    if (targetInputId) {
                        this.selectGround(groundData, { inputId: targetInputId, hiddenId: targetHiddenId });
                    }
                } else {
                    alert(res.message || "Failed to add ground.");
                }
            })
            .catch(err => {
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = `<i class="fas fa-check"></i> Save Ground`;
                }
                console.error(err);
                alert("Server error while saving ground.");
            });
        },

        /**
         * View ground match history modal
         */
        viewGroundHistory: function (groundId) {
            let modalEl = document.getElementById('cric-ground-history-modal');
            if (!modalEl) {
                const historyHtml = `
                <div class="modal fade" id="cric-ground-history-modal" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                        <div class="modal-content rounded-4 border-0 shadow-2xl">
                            <div class="modal-header bg-dark text-white">
                                <h6 class="modal-title fw-bold text-white mb-0" id="hist-modal-title">🏟️ Ground Match History</h6>
                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body p-3 bg-light" id="hist-modal-body">
                                <div class="text-center py-4 text-muted"><i class="fas fa-circle-notch fa-spin me-2"></i> Loading history...</div>
                            </div>
                        </div>
                    </div>
                </div>`;
                document.body.insertAdjacentHTML('beforeend', historyHtml);
                modalEl = document.getElementById('cric-ground-history-modal');
            }

            const titleEl = document.getElementById('hist-modal-title');
            const bodyEl = document.getElementById('hist-modal-body');
            bodyEl.innerHTML = `<div class="text-center py-4 text-muted"><i class="fas fa-circle-notch fa-spin me-2 text-success"></i> Loading ground matches...</div>`;

            const bsModal = new bootstrap.Modal(modalEl);
            bsModal.show();

            fetch(`app/api.php?action=get_ground&id=${groundId}`)
                .then(res => res.json())
                .then(res => {
                    if (res.status === 'success' && res.data) {
                        const g = res.data;
                        if (titleEl) titleEl.innerText = `🏟️ ${g.name} (${g.match_count || 0} Matches)`;
                    }
                });

            fetch(`app/api.php?action=get_ground_matches&id=${groundId}`)
                .then(res => res.json())
                .then(res => {
                    if (res.status === 'success') {
                        const matches = res.data || [];
                        if (matches.length === 0) {
                            bodyEl.innerHTML = `<div class="text-center py-5 text-muted small">No recorded matches played at this ground yet.</div>`;
                            return;
                        }

                        let html = `<div class="d-flex flex-column gap-2">`;
                        matches.forEach(m => {
                            html += `
                                <div class="card border-0 rounded-3 p-3 bg-white shadow-xs">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="badge bg-light text-dark border small fw-bold">${m.stage || 'Match'}</span>
                                        <small class="text-muted" style="font-size: 11px;">${m.start_time || ''}</small>
                                    </div>
                                    <div class="fw-bold text-dark mb-1" style="font-size: 13.5px;">${m.team1} vs ${m.team2}</div>
                                    <div class="small text-success fw-semibold" style="font-size: 11px;">
                                        ${m.winner ? (m.winner === 'abandoned' ? 'Abandoned' : `Winner: ${m.winner}`) : `Status: ${m.status}`}
                                    </div>
                                </div>
                            `;
                        });
                        html += `</div>`;
                        bodyEl.innerHTML = html;
                    } else {
                        bodyEl.innerHTML = `<div class="text-danger small text-center py-4">${res.message || 'Error'}</div>`;
                    }
                })
                .catch(() => {
                    bodyEl.innerHTML = `<div class="text-muted small text-center py-4">Failed to load match history.</div>`;
                });
        }
    };

    window.GroundManager = GroundManager;

})(window);
