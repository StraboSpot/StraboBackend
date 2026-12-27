/**
 * StraboField project page: loads every dataset of the project onto the map
 * that StraboFieldDatasetDetail/js/detail.js built, one vector layer each, and
 * runs the dataset list. Spots come from the dataset page's own feed. The
 * layers sit in one group, published as DatasetDetail.spotsLayer, so the image
 * basemap and strat section modes hide and restore them all together.
 */
(function () {
	'use strict';

	var cfg = window.DATASET_DETAIL_CONFIG || {};
	var detail = window.DatasetDetail;
	if (!detail || !detail.map || !cfg.datasets) return;

	var AUTO_LOAD_SPOTS = 15000;   // beyond this, datasets load when they are ticked
	var PARALLEL = 3;

	var map = detail.map;
	var $ = function (id) { return document.getElementById(id); };
	var main = $('pp-main'), listEl = $('pp-list');
	var reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	var wide = window.matchMedia('(min-width: 761px)');

	var matched = {};
	(cfg.matched || []).forEach(function (id) { matched[id] = true; });

	// state: '' not loaded, 'loading', 'ready', 'error'
	var datasets = cfg.datasets.map(function (d) {
		return { id: d.id, name: d.name, n: d.spots, hit: !!matched[d.id], on: true, state: '', layer: null, geo: 0 };
	});
	var full = datasets.filter(function (d) { return d.n > 0; });
	var empty = datasets.filter(function (d) { return d.n === 0; });
	var hits = full.filter(function (d) { return d.hit; });
	// Matches everywhere tell nothing apart.
	if (hits.length === full.length) { hits.forEach(function (d) { d.hit = false; }); hits = []; }
	full.sort(function (a, b) { return (b.hit ? 1 : 0) - (a.hit ? 1 : 0); });

	var group = new ol.layer.Group({ layers: [] });
	map.addLayer(group);
	detail.spotsLayer = group;
	detail.spotsById = {};
	detail.imagesById = {};
	detail.imageBasemapIds = {};
	detail.spotsData = { type: 'FeatureCollection', features: [], strat_section_ids: [] };
	var spotDataset = {};

	/* ------------------------------ loading ------------------------------ */

	function load(d) {
		if (d.state === 'ready') return Promise.resolve();
		if (d.promise) return d.promise;
		d.state = 'loading';
		var url = '/StraboFieldDatasetDetail/api/spots.php?dataset_id=' + encodeURIComponent(d.id) +
			'&owner=' + encodeURIComponent(cfg.owner_pkey);
		d.promise = fetch(url)
			.then(function (r) {
				if (!r.ok) throw new Error('HTTP ' + r.status);
				return r.json();
			})
			.then(function (data) { add(d, data); d.state = 'ready'; })
			.catch(function (err) {
				console.error('Dataset ' + d.id + ' could not be loaded:', err);
				d.state = 'error';
			})
			.then(function () { d.promise = null; draw(); });
		draw();
		return d.promise;
	}

	// The same indexes and the same rules as the dataset page (spots.js).
	function add(d, data) {
		var geographic = [];
		d.photos = [];
		(data.features || []).forEach(function (spot) {
			var p = spot && spot.properties;
			if (!p) return;
			if (p.id != null) {
				detail.spotsById[p.id] = spot;
				spotDataset[p.id] = d;
			}
			(Array.isArray(p.images) ? p.images : []).forEach(function (img) {
				if (!img || img.id == null) return;
				detail.imagesById[String(img.id)] = img;
				d.photos.push(String(img.id));
			});
			detail.spotsData.features.push(spot);
			if (!spot.geometry || p.image_basemap || p.strat_section_id) return;
			geographic = geographic.concat(DatasetDetailSymbology.explodeSpotOrientations(spot));
		});
		(data.image_basemap_ids || []).forEach(function (id) { detail.imageBasemapIds[String(id)] = true; });
		(data.strat_section_ids || []).forEach(function (id) {
			if (detail.spotsData.strat_section_ids.indexOf(id) < 0) detail.spotsData.strat_section_ids.push(id);
		});
		d.geo = geographic.length;
		if (!geographic.length) return;
		d.layer = new ol.layer.Vector({
			source: new ol.source.Vector({
				features: new ol.format.GeoJSON().readFeatures(
					{ type: 'FeatureCollection', features: geographic },
					{ featureProjection: 'EPSG:3857', dataProjection: 'EPSG:4326' })
			}),
			style: cachedStyle,
			visible: d.on
		});
		d.layer.set('name', 'spotsLayer');
		d.layer.setZIndex(drawOrder(geographic));
		group.getLayers().push(d.layer);
	}

	// Areas at the bottom, then lines, then points, so no dataset hides another.
	function drawOrder(features) {
		var n = { Point: 0, Line: 0, Polygon: 0 };
		features.forEach(function (f) {
			var t = f.geometry.type;
			n[/Point/.test(t) ? 'Point' : /Line/.test(t) ? 'Line' : 'Polygon']++;
		});
		if (n.Polygon >= n.Line && n.Polygon >= n.Point) return 2;
		return n.Line >= n.Point ? 3 : 4;
	}

	var styles = new WeakMap();
	function cachedStyle(feature) {
		if (!styles.has(feature)) styles.set(feature, DatasetDetailSpots.styleForFeature(feature));
		return styles.get(feature);
	}

	function loadAll(list) {
		var next = 0;
		function worker() {
			if (next >= list.length) return Promise.resolve();
			return load(list[next++]).then(worker);
		}
		var lanes = [];
		for (var i = 0; i < PARALLEL; i++) lanes.push(worker());
		return Promise.all(lanes);
	}

	function offerSections(autoEnter) {
		var strat = window.DatasetDetailStratSection;
		if (!strat || !strat.offerSections) return;
		var old = $('ds-strat-panel');
		if (old) old.remove();
		var geo = full.reduce(function (n, d) { return n + d.geo; }, 0);
		strat.offerSections(detail.spotsData, autoEnter ? geo : 1);
	}

	/* -------------------------------- map -------------------------------- */

	var moved = false;
	map.on('pointerdrag', function () { moved = true; });
	map.getTargetElement().addEventListener('wheel', function () { moved = true; }, { passive: true });

	function leavePixelModes() {
		if (window.DatasetDetailImageBasemap && DatasetDetailImageBasemap.isActive()) DatasetDetailImageBasemap.exit();
		if (window.DatasetDetailStratSection && DatasetDetailStratSection.isActive()) DatasetDetailStratSection.exit();
	}

	function pixelMode() { return $('dataset-detail-root').classList.contains('ds-pixel-mode'); }

	function zoomTo(list, duration) {
		var extent = ol.extent.createEmpty();
		list.forEach(function (d) { if (d.layer) ol.extent.extend(extent, d.layer.getSource().getExtent()); });
		if (ol.extent.isEmpty(extent) || pixelMode()) return;
		map.updateSize();
		map.getView().cancelAnimations();
		map.getView().fit(extent, { padding: [60, 60, 60, 60], maxZoom: 18, duration: reduced ? 0 : duration });
	}

	/* ---------------------------- spot details --------------------------- */

	var halo = new ol.layer.Vector({
		source: new ol.source.Vector(),
		zIndex: 1,
		style: new ol.style.Style({
			image: new ol.style.Circle({
				radius: 16,
				stroke: new ol.style.Stroke({ color: '#FFB300', width: 4 }),
				fill: new ol.style.Fill({ color: 'rgba(255, 179, 0, 0.20)' })
			}),
			stroke: new ol.style.Stroke({ color: '#FFB300', width: 7 })
		})
	});
	group.getLayers().push(halo);

	// Around the dataset page's sidebar: mark the spot and name its dataset.
	var sidebar = window.DatasetDetailSidebar;
	var plainOpen = sidebar.open, plainClose = sidebar.close;
	sidebar.close = function () { halo.getSource().clear(); plainClose(); };
	sidebar.open = function (spot) {
		plainOpen(spot);
		var el = $('dataset-sidebar'), p = spot.properties || {}, d = spotDataset[p.id];
		el.scrollTop = 0;
		var x = el.querySelector('.ds-close');
		if (x) x.addEventListener('click', function () { halo.getSource().clear(); });

		halo.getSource().clear();
		if (spot.geometry && !p.image_basemap && !p.strat_section_id) {
			halo.getSource().addFeatures(new ol.format.GeoJSON().readFeatures(
				{ type: 'Feature', geometry: spot.geometry, properties: {} },
				{ featureProjection: 'EPSG:3857', dataProjection: 'EPSG:4326' }));
			uncover(halo.getSource().getExtent(), el.offsetWidth);
		}

		var info = el.querySelector('.ds-section[data-title="Spot Info"] .ds-kv');
		if (!d || !info) return;
		var dt = document.createElement('dt'), dd = document.createElement('dd'), a = document.createElement('a');
		dt.textContent = 'Dataset';
		dd.textContent = d.name;
		a.className = 'pp-only';
		a.href = '/StraboFieldDatasetDetail/?dataset_id=' + encodeURIComponent(d.id) + '&owner=' + encodeURIComponent(cfg.owner_pkey);
		a.textContent = 'Open only this dataset';
		dd.appendChild(document.createElement('br'));
		dd.appendChild(a);
		info.insertBefore(dd, info.firstChild);
		info.insertBefore(dt, dd);
	};

	// Moves the map when the open details pane would cover the chosen spot.
	function uncover(extent, paneWidth) {
		var width = map.getSize()[0], room = width - paneWidth;
		if (room < 200) return;
		var at = map.getPixelFromCoordinate(ol.extent.getCenter(extent));
		if (!at || at[0] < room - 30) return;
		var view = map.getView(), c = view.getCenter();
		view.animate({
			center: [c[0] + (at[0] - room / 2) * view.getResolution(), c[1]],
			duration: reduced ? 0 : 300
		});
	}

	/* ---------------------------- dataset list --------------------------- */

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (text != null) e.textContent = text;
		return e;
	}

	function buildRow(d) {
		var row = el('div', 'pp-row'), label = el('label'), box = el('input');
		box.type = 'checkbox';
		box.setAttribute('aria-label', 'Show ' + d.name + ' on the map');
		box.addEventListener('change', function () { show(d, box.checked); });
		label.appendChild(box);
		var name = el('button', 'pp-name');
		name.type = 'button';
		name.title = 'Zoom to this dataset';
		name.appendChild(el('span', '', d.name));
		if (d.hit) {
			name.appendChild(el('br'));
			name.appendChild(el('span', 'pp-hit', 'Matches your search'));
		}
		d.note = el('span', 'pp-err');
		name.appendChild(d.note);
		name.addEventListener('click', function () {
			moved = true;
			leavePixelModes();
			setList(false, true);
			show(d, true).then(function () { zoomTo([d], 600); });
		});
		row.appendChild(label);
		row.appendChild(name);
		row.appendChild(el('span', 'pp-count', d.n.toLocaleString('en-US')));
		d.row = row;
		d.box = box;
		return row;
	}

	function buildList() {
		full.forEach(function (d, i) {
			if (hits.length && i === hits.length) listEl.appendChild(el('div', 'pp-group', 'Other datasets'));
			listEl.appendChild(buildRow(d));
		});
		if (empty.length) {
			listEl.appendChild(el('div', 'pp-group', 'Without spots'));
			empty.forEach(function (d) { listEl.appendChild(el('div', 'pp-empty', d.name)); });
		}
		if (hits.length) {
			$('pp-match').textContent = hits.length === 1
				? 'Your search matched in 1 dataset. The map is zoomed to it.'
				: 'Your search matched in ' + hits.length + ' datasets. They are listed first.';
			$('pp-match').hidden = false;
		}
		$('pp-all').hidden = full.length < 2;
	}

	// Shows or hides a dataset, loading it first when needed.
	function show(d, on) {
		d.on = on;
		if (d.layer) d.layer.setVisible(on);
		if (!on || d.state === 'ready') { draw(); return Promise.resolve(); }
		return load(d).then(function () {
			if (d.layer) d.layer.setVisible(d.on);
			offerSections(false);
		});
	}

	function draw() {
		var on = 0, loading = 0, failed = 0;
		full.forEach(function (d) {
			if (d.on) on++;
			if (d.on && d.state === 'loading') loading++;
			if (d.state === 'error') failed++;
			d.box.checked = d.on;
			d.row.classList.toggle('pp-off', !d.on);
			d.note.textContent = d.state === 'error' ? 'Could not be loaded. Click to try again.'
				: (d.state === 'ready' && !d.geo ? 'No spots with a place on the map' : '');
		});
		$('pp-all').textContent = on === full.length ? 'Hide all' : 'Show all';
		$('pp-open').textContent = 'Datasets (' + on + ' of ' + full.length + ' shown)';
		var status = !full.length ? 'This project has no spots yet'
			: loading ? 'Loading spots...'
			: !on ? 'All datasets are hidden'
			: failed ? 'Some datasets could not be loaded' : '';
		$('pp-status').textContent = status;
		$('pp-status').hidden = !status;
	}

	$('pp-all').addEventListener('click', function () {
		var on = !full.every(function (d) { return d.on; });
		full.forEach(function (d) {
			d.on = on;
			if (d.layer) d.layer.setVisible(on);
		});
		draw();
		if (on) loadAll(full).then(function () { offerSections(false); });
	});

	// Wide screens put the list away beside the map; a phone lays it over the map.
	function setList(open, phoneOnly) {
		if (wide.matches) {
			if (phoneOnly) return;
			main.classList.toggle('pp-shut', !open);
		} else {
			main.classList.toggle('pp-list-open', open);
		}
		map.updateSize();
		if (!phoneOnly) $(open ? 'pp-fold' : 'pp-open').focus({ preventScroll: true });
	}
	$('pp-open').addEventListener('click', function () { setList(true); });
	$('pp-fold').addEventListener('click', function () { setList(false); });
	$('pp-done').addEventListener('click', function () { setList(false); });

	// For the downloads: the ticked datasets, with their photo ids once loaded.
	detail.shownDatasets = function () {
		return full.filter(function (d) { return d.on; }).map(function (d) {
			return { id: d.id, photos: d.state === 'ready' ? d.photos : null };
		});
	};

	/* -------------------------------- start ------------------------------ */

	// With one dataset there is nothing to choose: the map gets the room.
	if (datasets.length < 2) main.classList.add('pp-shut', 'pp-single');
	buildList();

	var sum = 0, first = [], later = [];
	full.forEach(function (d) {
		sum += d.n;
		if (!first.length || sum <= AUTO_LOAD_SPOTS) first.push(d);
		else { later.push(d); d.on = false; }
	});
	if (later.length) {
		$('pp-large').textContent = 'This is a large project. Tick a dataset to load it.';
		$('pp-large').hidden = false;
	}
	draw();
	map.updateSize();

	var focus = hits.filter(function (d) { return first.indexOf(d) >= 0; });
	(focus.length ? loadAll(focus) : loadAll(first.slice(0, 1)))
		.then(function () {
			if (!moved) zoomTo(focus.length ? focus : first, 0);
			return loadAll(first);
		})
		.then(function () {
			if (!moved && !focus.length) zoomTo(first, 600);
			offerSections(true);
		});
})();
