            <?php
            $mapSelectedCountry = $view === 'countries'
                ? (string) ($selectedCountry['country_code'] ?? '')
                : $requestedCountry;
            ?>
            <section class="stats-country-map" aria-label="<?= e(t('stats.world_map')) ?>">
                <div class="stats-country-map-viewport" id="stats-country-map-viewport">
                    <iframe
                        id="stats-country-world-map"
                        src="<?= e(base_url('assets/maps/world.svg')) ?>"
                        sandbox="allow-same-origin"
                        aria-label="<?= e(t('stats.world_map')) ?>"
                        data-selected-country="<?= e($mapSelectedCountry) ?>"
                        title="<?= e(t('stats.world_map')) ?>"
                    ></iframe>
                    <div class="stats-country-map-tooltip" id="stats-country-map-tooltip" role="status" aria-live="polite"></div>
                </div>
            </section>
            <script nonce="<?= e((string) ($GLOBALS['app_csp_nonce'] ?? '')) ?>">
            (() => {
                const mapObject = document.getElementById('stats-country-world-map');
                const mapViewport = document.getElementById('stats-country-map-viewport');
                const tooltip = document.getElementById('stats-country-map-tooltip');
                const viewerMode = <?= json_encode($view, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                const countries = <?= json_encode($countryMapData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                const selectedCountry = String(mapObject?.dataset.selectedCountry || '').toLowerCase();
                if (!(mapObject instanceof HTMLIFrameElement) || !(mapViewport instanceof HTMLElement)) return;

                let mapInitialized = false;
                let mapSvg = null;
                let selectionRequest = 0;
                let mapScrollFrame = 0;
                const updateMapScrollEffect = () => {
                    mapScrollFrame = 0;
                    const scrollTop = Math.max(
                        window.scrollY,
                        document.documentElement.scrollTop,
                        document.body.scrollTop
                    );
                    const scrollRatio = scrollTop / Math.max(1, mapViewport.clientHeight);
                    mapViewport.style.filter = `blur(${scrollRatio * 0.25}rem)`;
                };
                const scheduleMapScrollEffect = () => {
                    if (mapScrollFrame) return;
                    mapScrollFrame = window.requestAnimationFrame(updateMapScrollEffect);
                };
                window.addEventListener('scroll', scheduleMapScrollEffect, { passive: true });
                document.addEventListener('scroll', scheduleMapScrollEffect, { passive: true, capture: true });
                window.addEventListener('resize', scheduleMapScrollEffect, { passive: true });
                scheduleMapScrollEffect();
                const filterCountryList = () => {
                    const input = document.getElementById('stats-country-search');
                    const query = input instanceof HTMLInputElement ? input.value.trim().toLowerCase() : '';
                    document.querySelectorAll('.stats-viewer-panel-countries [data-country-search]').forEach((item) => {
                        item.hidden = !String(item.dataset.countrySearch || '').includes(query);
                    });
                };
                const updateContinentHighlight = () => {
                    if (!mapSvg) return;
                    const filter = document.getElementById('stats-continent-filter');
                    const selectedContinent = filter instanceof HTMLSelectElement ? filter.value : '';
                    mapSvg.querySelectorAll('.continent').forEach((continent) => {
                        continent.classList.toggle('selectable', selectedContinent === '' || continent.id === selectedContinent);
                    });
                };
                const updateSubdivisionVisibility = () => {
                    if (!mapSvg) return;
                    const toggle = document.getElementById('stats-show-subdivisions');
                    const visible = toggle instanceof HTMLInputElement && toggle.checked;
                    mapSvg.querySelectorAll('.land-with-states').forEach((country) => {
                        country.classList.toggle('subdivided', visible);
                    });
                };
                const updateSubdivisionOptions = (countryCode) => {
                    const select = document.getElementById('stats-subdivision-filter');
                    if (!(select instanceof HTMLSelectElement)) return;
                    const noneOption = select.querySelector('option[value=""]')?.cloneNode(true);
                    const country = mapSvg?.getElementById(String(countryCode || '').toLowerCase());
                    const subdivisions = country
                        ? Array.from(country.querySelectorAll('.state')).map((state) => ({
                            id: state.id,
                            name: state.querySelector('title')?.textContent.trim() || state.id,
                        })).sort((first, second) => first.name.localeCompare(second.name))
                        : [];
                    select.replaceChildren(...(noneOption ? [noneOption] : []));
                    subdivisions.forEach((subdivision) => {
                        const option = document.createElement('option');
                        option.value = subdivision.id;
                        option.textContent = subdivision.name;
                        select.appendChild(option);
                    });
                    select.disabled = subdivisions.length === 0;
                };
                const updateSubdivisionSelection = (subdivisionId) => {
                    if (!mapSvg) return;
                    mapSvg.querySelectorAll('.state.selected').forEach((state) => state.classList.remove('selected'));
                    const selected = mapSvg.getElementById(String(subdivisionId || ''));
                    if (selected?.classList.contains('state')) selected.classList.add('selected');
                };
                const updateMapSelection = (countryCode) => {
                    if (!mapSvg) return;
                    mapSvg.querySelectorAll('[data-country-code].selected').forEach((land) => land.classList.remove('selected'));
                    updateSubdivisionSelection('');
                    const code = String(countryCode || '').toLowerCase();
                    mapSvg.getElementById(code)?.classList.add('selected');
                    updateSubdivisionOptions(code);
                };
                const selectCountry = async (countryCode, updateHistory = true) => {
                    const code = String(countryCode || '').toUpperCase();
                    const country = countries[code];
                    if (!country) return false;
                    if (viewerMode !== 'countries') {
                        const countryFilter = document.getElementById('stats-country-filter');
                        if (!(countryFilter instanceof HTMLSelectElement)) return false;
                        countryFilter.value = code;
                        countryFilter.dispatchEvent(new Event('change', { bubbles: true }));
                        updateMapSelection(code);
                        return true;
                    }
                    const requestId = ++selectionRequest;
                    const currentGrid = document.querySelector('.stats-viewer-panel-countries .stats-viewer-grid');
                    if (!(currentGrid instanceof HTMLElement)) return false;
                    const oldSearch = document.getElementById('stats-country-search');
                    const searchValue = oldSearch instanceof HTMLInputElement ? oldSearch.value : '';
                    const oldList = currentGrid.querySelector('.stats-player-list');
                    const oldScroll = oldList instanceof HTMLElement ? oldList.scrollTop : 0;

                    try {
                        const response = await fetch(country.url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                        if (requestId !== selectionRequest) return true;
                        if (!response.ok) return false;
                        const html = await response.text();
                        if (requestId !== selectionRequest) return true;
                        const parsed = new DOMParser().parseFromString(html, 'text/html');
                        const nextGrid = parsed.querySelector('.stats-viewer-panel-countries .stats-viewer-grid');
                        if (!(nextGrid instanceof HTMLElement)) return false;
                        currentGrid.replaceWith(nextGrid);
                        const nextSearch = document.getElementById('stats-country-search');
                        if (nextSearch instanceof HTMLInputElement) nextSearch.value = searchValue;
                        const nextList = nextGrid.querySelector('.stats-player-list');
                        if (nextList instanceof HTMLElement) nextList.scrollTop = oldScroll;
                        nextGrid.querySelectorAll('[data-country-code]').forEach((item) => {
                            item.classList.toggle('active', item.dataset.countryCode === code);
                        });
                        filterCountryList();
                        updateMapSelection(code);
                        if (updateHistory) window.history.pushState({ country: code }, '', country.url);
                        return true;
                    } catch (error) {
                        return requestId !== selectionRequest;
                    }
                };

                document.addEventListener('click', async (event) => {
                    const clearSearchButton = event.target.closest?.('#stats-country-search-clear');
                    if (clearSearchButton) {
                        const input = document.getElementById('stats-country-search');
                        if (input instanceof HTMLInputElement) {
                            input.value = '';
                            filterCountryList();
                            input.focus();
                        }
                        return;
                    }
                    const countryLink = viewerMode === 'countries'
                        ? event.target.closest?.('.stats-viewer-panel-countries a[data-country-code]')
                        : null;
                    if (!countryLink) return;
                    const countryCode = countryLink.dataset.countryCode || '';
                    if (!countries[countryCode]) return;
                    event.preventDefault();
                    if (!await selectCountry(countryCode)) window.location.href = countryLink.href;
                });
                document.addEventListener('input', (event) => {
                    if (event.target?.id === 'stats-country-search') filterCountryList();
                });
                document.addEventListener('change', (event) => {
                    if (event.target?.id === 'stats-continent-filter') updateContinentHighlight();
                    if (event.target?.id === 'stats-show-subdivisions') updateSubdivisionVisibility();
                    if (event.target?.id === 'stats-subdivision-filter') {
                        updateSubdivisionSelection(event.target.value);
                    }
                    if (event.target?.id === 'stats-country-filter') {
                        updateMapSelection(event.target.value);
                    }
                });
                document.addEventListener('DOMContentLoaded', () => {
                    updateMapSelection(selectedCountry);
                    updateContinentHighlight();
                    updateSubdivisionVisibility();
                }, { once: true });
                window.addEventListener('popstate', () => {
                    const url = new URL(window.location.href);
                    const fallbackCountry = viewerMode === 'countries' ? Object.keys(countries)[0] || '' : '';
                    const code = String(url.searchParams.get('country') || fallbackCountry).toUpperCase();
                    if (code === '') {
                        const countryFilter = document.getElementById('stats-country-filter');
                        if (countryFilter instanceof HTMLSelectElement) {
                            countryFilter.value = '';
                            countryFilter.dispatchEvent(new Event('change', { bubbles: true }));
                        }
                        updateMapSelection('');
                    } else if (countries[code]) {
                        selectCountry(code, false);
                    }
                });

                const initializeMap = () => {
                    if (mapInitialized) return;
                    const svgDocument = mapObject.contentDocument;
                    const svg = svgDocument?.documentElement;
                    if (!svg || svg.namespaceURI !== 'http://www.w3.org/2000/svg') return;
                    mapInitialized = true;
                    mapSvg = svg;
                    svg.querySelectorAll('.land-with-states .state title').forEach((title) => title.remove());
                    const mapWidth = Number.parseFloat(svg.getAttribute('width') || '');
                    const mapHeight = Number.parseFloat(svg.getAttribute('height') || '');
                    svg.style.setProperty('width', `${mapWidth}px`);
                    svg.style.setProperty('height', `${mapHeight}px`);
                    svg.style.setProperty('display', 'block');
                    svg.style.setProperty('position', 'absolute');
                    svg.style.setProperty('left', '50%');
                    svg.style.setProperty('top', '0');
                    svg.style.setProperty('margin-left', `${-mapWidth / 2}px`);
                    svg.style.setProperty('margin-top', '0');
                    svg.style.setProperty('transform-origin', 'top left');
                    svg.style.setProperty('pointer-events', 'all');
                    svg.style.setProperty('cursor', 'grab');
                    svg.style.setProperty('outline', 'none', 'important');
                    const focusResetStyle = svgDocument.createElementNS('http://www.w3.org/2000/svg', 'style');
                    focusResetStyle.textContent = `
                        svg, svg *,
                        svg:focus, svg:focus-visible,
                        svg *:focus, svg *:focus-visible,
                        [data-country-code]:focus, [data-country-code]:focus-visible {
                            outline: none !important;
                            -webkit-tap-highlight-color: transparent;
                        }
                    `;
                    svg.appendChild(focusResetStyle);

                    const maxPoints = Math.max(1, ...Object.values(countries).map((country) => Number(country.points) || 0));
                    const countryHeatPaths = [];
                    Object.entries(countries).forEach(([code, country]) => {
                        const land = svg.getElementById(code.toLowerCase());
                        if (!land) return;
                        land.dataset.countryCode = code;
                        land.setAttribute('tabindex', '0');
                        land.setAttribute('role', 'link');
                        land.setAttribute('aria-label', country.name);
                        land.style.setProperty('outline', 'none', 'important');
                        const title = svgDocument.createElementNS('http://www.w3.org/2000/svg', 'title');
                        title.textContent = country.name;
                        land.insertBefore(title, land.firstChild);

                        const ratio = Math.sqrt((Number(country.points) || 0) / maxPoints);
                        const paths = Array.from(land.querySelectorAll('path:not(.state)'));
                        countryHeatPaths.push({ ratio, paths });
                        if (code.toLowerCase() === selectedCountry) land.classList.add('selected');
                    });

                    const setMapTheme = () => {
                        const dark = document.documentElement.dataset.theme === 'dark';
                        svg.dataset.theme = dark ? 'dark' : 'light';
                        svg.style.colorScheme = dark ? 'dark' : 'light';
                        svg.style.setProperty('background', 'transparent');
                        mapObject.style.colorScheme = dark ? 'dark' : 'light';
                        svg.style.setProperty('--color-world-land-fill', dark ? '#242d3b' : '#d9dde3');
                        svg.style.setProperty('--color-world-land-stroke', dark ? '#141923' : '#ffffff');
                        svg.style.setProperty('--color-pc-button-bg', getComputedStyle(document.documentElement).getPropertyValue('--color-pc-button-bg').trim() || '#1688c3');
                        countryHeatPaths.forEach(({ ratio, paths }) => {
                            const fill = dark
                                ? `hsl(206 ${48 + ratio * 18}% ${20 + ratio * 14}%)`
                                : `hsl(202 72% ${91 - ratio * 44}%)`;
                            paths.forEach((path) => {
                                path.style.fill = fill;
                            });
                        });
                    };
                    setMapTheme();
                    new MutationObserver(setMapTheme).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
                    updateMapSelection(selectedCountry);
                    updateContinentHighlight();
                    updateSubdivisionVisibility();

                    let zoom = 1;
                    let offsetX = 0;
                    let offsetY = 0;
                    let pointerStart = null;
                    let dragged = false;
                    const updateTransform = () => {
                        svg.style.transform = `translate(${offsetX}px, ${offsetY}px) scale(${zoom})`;
                    };
                    const zoomBy = (amount) => {
                        zoom = Math.min(3.5, Math.max(0.75, zoom + amount));
                        updateTransform();
                    };
                    const blurActiveMapElement = () => {
                        if (typeof svgDocument.activeElement?.blur === 'function') {
                            svgDocument.activeElement.blur();
                        }
                    };
                    svg.addEventListener('mousedown', (event) => {
                        event.preventDefault();
                        blurActiveMapElement();
                    });
                    svg.addEventListener('pointerdown', (event) => {
                        if (event.button !== 0) return;
                        pointerStart = { x: event.clientX, y: event.clientY, offsetX, offsetY };
                        dragged = false;
                        blurActiveMapElement();
                    });
                    svg.addEventListener('pointermove', (event) => {
                        const land = event.target.closest?.('[data-country-code]');
                        const code = land?.dataset.countryCode || '';
                        const country = countries[code];
                        if (country && tooltip && !pointerStart) {
                            tooltip.textContent = country.name;
                            const frameRect = mapObject.getBoundingClientRect();
                            const shellRect = mapViewport.getBoundingClientRect();
                            tooltip.style.left = `${event.clientX + frameRect.left - shellRect.left + 12}px`;
                            tooltip.style.top = `${event.clientY + frameRect.top - shellRect.top + 12}px`;
                            tooltip.classList.add('is-visible');
                        } else if (!pointerStart) {
                            tooltip?.classList.remove('is-visible');
                        }
                        if (pointerStart) {
                            const dx = event.clientX - pointerStart.x;
                            const dy = event.clientY - pointerStart.y;
                            if (Math.hypot(dx, dy) > 4) dragged = true;
                            offsetX = pointerStart.offsetX + dx;
                            offsetY = pointerStart.offsetY + dy;
                            updateTransform();
                        }
                    });
                    svg.addEventListener('pointerup', () => {
                        pointerStart = null;
                        blurActiveMapElement();
                    });
                    svg.addEventListener('pointercancel', () => {
                        pointerStart = null;
                        blurActiveMapElement();
                    });
                    svg.addEventListener('pointerleave', () => {
                        pointerStart = null;
                        dragged = false;
                        tooltip?.classList.remove('is-visible');
                        blurActiveMapElement();
                    });
                    svg.addEventListener('wheel', (event) => {
                        if (!event.shiftKey && !event.ctrlKey) return;
                        event.preventDefault();
                        zoomBy(event.deltaY < 0 ? 0.1 : -0.1);
                    }, { passive: false });
                    svg.addEventListener('click', (event) => {
                        blurActiveMapElement();
                        if (dragged) {
                            dragged = false;
                            event.preventDefault();
                            event.stopPropagation();
                            return;
                        }
                        const land = event.target.closest?.('[data-country-code]');
                        const code = land?.dataset.countryCode || '';
                        const country = countries[code];
                        if (!country) return;
                        const continent = land.closest('.continent');
                        if (!continent?.classList.contains('selectable')) return;
                        const subdivision = event.target.closest?.('.state');
                        selectCountry(code).then((selected) => {
                            if (!selected) {
                                window.location.href = country.url;
                                return;
                            }
                            if (subdivision) {
                                const select = document.getElementById('stats-subdivision-filter');
                                if (select instanceof HTMLSelectElement) {
                                    select.value = subdivision.id;
                                    updateSubdivisionSelection(subdivision.id);
                                }
                            }
                        });
                    });
                    svg.addEventListener('keydown', (event) => {
                        if (event.key !== 'Enter' && event.key !== ' ') return;
                        const land = event.target.closest?.('[data-country-code]');
                        const country = countries[land?.dataset.countryCode || ''];
                        if (country) window.location.href = country.url;
                    });
                };
                mapObject.addEventListener('load', initializeMap, { once: true });
                if (mapObject.contentDocument?.readyState === 'complete') initializeMap();
            })();
            </script>
