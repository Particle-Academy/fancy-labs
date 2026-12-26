<?php

declare(strict_types=1);

/*
 * One defect at a time, planted in a COPY of the built fixture, and the checks
 * that must fail for it. broken-<name>.json beside this file is what the real
 * browser then showed; recapture with tests/Support/map-controls.php.
 *
 * name => [file, code to replace, replacement, checks that must fail]
 */
$map = 'node_modules/@particle-academy/fancy-map/dist/index.js';
$leaflet = 'node_modules/@particle-academy/fancy-map/dist/leaflet.js';

return [
    // ---- what the page draws
    'vendored-copy' => ['app/main.tsx', "from '@particle-academy/fancy-map", "from './vendored-map",
        ['executed']],
    'no-credit' => [$leaflet, 'attribution: options.attribution ?? OSM_ATTRIBUTION', 'attribution: ""',
        ['surface']],
    'public-tiles' => [$leaflet, 'options.tileUrl ?? OSM_URL', 'OSM_URL',
        ['tiles', 'quiet']],
    'no-title' => [$leaflet, 'title: m.label', 'title: undefined',
        ['markers', 'hostile-text']],

    // ---- the site's theme
    'fixed-colour' => [$leaflet, 'background:var(--fancy-map-pin,var(--fancy-p-info-600,#2563eb))', 'background:#2563eb',
        ['theme-palette', 'theme-pin-tokens', 'theme-own-colour', 'marker-update']],
    'other-default' => [$leaflet, 'var(--fancy-p-info-600,#2563eb)', 'var(--fancy-p-info-600,#dc2626)',
        ['theme-default']],
    'no-focus-token' => [$leaflet, 'var(--fancy-focus,#2563eb)', '#2563eb',
        ['theme-palette']],
    'white-border' => [$leaflet, 'border:2px solid var(--fancy-map-pin-on,#fff)', 'border:2px solid #fff',
        ['theme-pin-tokens']],
    'redrawn-on-theme' => [$leaflet, 'const currentView = () => {',
        'new MutationObserver(() => markerLayers.forEach((l, id) => l.setIcon(iconFor(markerData.get(id))))).observe(document.documentElement, { attributes: true }); const currentView = () => {',
        ['theme-live']],

    // ---- the controlled camera
    'silent-camera' => [$leaflet, 'emit("viewchange", currentView());', '',
        ['view-pan', 'view-zoom', 'view-set-any-time', 'follow', 'position', 'fit', 'handle']],
    'deaf-camera' => [$map, 'h.setView(view, true);', '',
        ['view-return', 'view-set', 'view-set-any-time', 'fit', 'unmount-zooming']],
    'no-way-back' => [$map, 'lastEmitted.current && viewsClose(lastEmitted.current, view)', 'viewsClose({ center: { lat: 0, lng: 0 }, zoom: 4 }, view) || lastEmitted.current && viewsClose(lastEmitted.current, view)',
        ['view-return']],
    'dropped-mid-zoom' => [$leaflet, 'if (still()) {', 'if (true) {',
        ['view-set-any-time']],

    // ---- selection, clicks and markers
    'thin-selection' => [$leaflet, 'marker: markerData.get(m.id) ?? m', 'marker: { id: m.id }',
        ['select']],
    'ring-lost' => [$leaflet, '${m.id === selected ? " is-selected" : ""}', '',
        ['select-set']],
    'swapped-click' => [$leaflet, 'position: { lat: e.latlng.lat, lng: e.latlng.lng }', 'position: { lat: e.latlng.lng, lng: e.latlng.lat }',
        ['map-click']],
    'stale-drop' => [$leaflet, 'const ll = marker.getLatLng();', 'const ll = m.position;',
        ['marker-drag']],
    'never-removed' => [$leaflet, 'marker.remove();', '',
        ['marker-update', 'hostile-text']],
    'never-moved' => [$leaflet, 'existing.setLatLng([m.position.lat, m.position.lng]);', '',
        ['view-set-any-time', 'marker-update', 'follow', 'position']],
    'no-tooltip' => [$leaflet, 'marker.bindTooltip(esc(m.label));', '',
        ['label', 'hostile-text']],
    'old-label' => [$leaflet, 'relabel(existing, m.label);', '',
        ['label-update']],
    'raw-label' => [$leaflet, 'marker.bindTooltip(esc(m.label));', 'marker.bindTooltip(m.label);',
        ['hostile-text', 'quiet']],

    // ---- live tracking, fitting and the handle
    'no-follow' => [$map, 'h.setView({ center: m.position }, true);', '',
        ['view-set-any-time', 'follow', 'position']],
    'watch-left-open' => [$map, 'navigator.geolocation.clearWatch(id)', 'void 0',
        ['position']],
    'silent-refusal' => [$map, '(err) => setError(err.message)', '() => {}',
        ['position-refused']],
    'fit-keeps-zoom' => [$leaflet, 'map.fitBounds(bounds, { padding: [padding, padding], ...jump ? { animate: false } : {} });', 'map.panTo(bounds.getCenter());',
        ['view-set-any-time', 'fit', 'handle']],
    'no-unsubscribe' => [$leaflet, 'set.delete(cb);', '',
        ['handle']],

    // ---- leaving, swapping and the server
    'never-destroyed' => [$map, 'handle?.destroy();', '',
        ['unmount', 'unmount-early', 'provider-swap']],
    'never-given-up' => [$map, 'wanted.abort();', '',
        ['unmount-early', 'provider-swap-early']],
    'late-to-give-up' => [$leaflet, 'mount.signal?.throwIfAborted();', '',
        ['provider-swap-early']],
    'zoom-outlives-map' => [$leaflet, 'map._animatingZoom = false;', '',
        ['unmount-zooming', 'quiet']],
    'needs-a-window' => ['node_modules/@particle-academy/fancy-map/dist/index.cjs', 'var EMPTY_MARKERS = [];', 'var EMPTY_MARKERS = []; window.fancyMap = true;',
        ['server-render']],
    'client-only-text' => [$map, '"data-fancy-map": provider.name,', '"data-fancy-map": provider.name, children: typeof window === "undefined" ? null : "Loading",',
        ['hydrate']],
    'logs-an-error' => [$leaflet, 'warnIfStylesheetMissing();
      const map', 'console.error("[fancy-map] planted"); const map',
        ['quiet']],
];
