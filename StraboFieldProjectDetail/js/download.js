/**
 * Downloads of the project page: the whole project, the datasets ticked in the
 * list beside the map, or one dataset, in every
 * format of the dataset page. The links name the owner, so the files hold the
 * copy on the page; the server checks the access again. Photos are packed in
 * the background (exportjobs) and wait in My Exports.
 */
(function () {
	'use strict';

	var cfg = window.DATASET_DETAIL_CONFIG;
	var button = document.getElementById('pp-download');
	var dialog = document.getElementById('pp-dialog');
	if (!cfg || !button || !dialog) return;
	var title = document.getElementById('pp-dialog-title');
	var body = document.getElementById('pp-dialog-body');
	var datasets = cfg.datasets.filter(function (d) { return d.spots > 0; });
	var SHOWN = 'shown';
	var chosen = '';      // '' = the whole project, SHOWN = the ticked datasets, else a dataset id
	var shown = window.DatasetDetail.shownDatasets || function () { return []; };
	function ticks() { return shown().map(function (d) { return d.id; }).sort().join(','); }
	var lastTicks = ticks();

	// [name, address], address(ids, whole project?)
	var up = '&userpkey=' + encodeURIComponent(cfg.owner_pkey);
	var pid = encodeURIComponent(cfg.project_id);
	function direct(type) { return function (ids) { return '/searchdownload?type=' + type + up + '&dsids=' + ids; }; }
	function byProject(type) {
		return function (ids, whole) { return whole ? '/searchdownload?type=' + type + up + '&projectid=' + pid : direct(type)(ids); };
	}
	var FORMATS = [
		['Shapefile', function (ids) { return '/chooseshapefile?dsids=' + ids + up; }],
		['KMZ', direct('kml')],
		['XLS', direct('xls')],
		['GeoPackage', byProject('gpkg')],
		['GeoJSON', direct('geojson')],
		['Stereonet Mobile', direct('stereonet')],
		['Field Book', function (ids, whole) { return '/fieldbook_build?' + (whole ? 'projectid=' + pid : 'dsids=' + ids) + up; }],
		['Sample List', byProject('sample_list')],
		['USGS GeMS', function (ids) { return '/gems_export?dsids=' + ids + up; }],
		['Strat Section(s)', function (ids) { return '/dataset_strat_sections?dataset_ids=' + ids + '&owner=' + cfg.owner_pkey; }],
		['Image Basemaps', function (ids) { return '/image_basemaps?dataset_ids=' + ids + '&owner=' + cfg.owner_pkey; }]
	];
	// These open a page of their own; the others are files, and the map stays.
	var PAGES = { 'Shapefile': 1, 'Field Book': 1, 'USGS GeMS': 1, 'Strat Section(s)': 1, 'Image Basemaps': 1 };

	// One file of more spots than this can use up the server's memory (12-27: 29,000
	// spots took 1.3 GB, 58,000 did not finish). These lists only read a few of them.
	var MAX_WHOLE = 30000;
	var ANY_SIZE = { 'Strat Section(s)': 1, 'Image Basemaps': 1 };

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) e.className = cls;
		if (text != null) e.textContent = text;
		return e;
	}
	function picked() {
		var ids = chosen === SHOWN ? shown().map(function (d) { return d.id; }) : [chosen];
		return datasets.filter(function (d) { return !chosen || ids.indexOf(d.id) >= 0; });
	}
	function photoCount() {
		if (!chosen) return cfg.photos;
		// A spot can sit in two datasets: count its photos once.
		if (chosen === SHOWN && shown().every(function (d) { return d.photos; })) {
			var seen = {};
			shown().forEach(function (d) { d.photos.forEach(function (id) { seen[id] = 1; }); });
			return Object.keys(seen).length;
		}
		return picked().reduce(function (n, d) { return n + d.photos; }, 0);
	}
	function scopeName() {
		return !chosen ? 'the whole project' : chosen === SHOWN ? picked().length + ' datasets' : picked()[0].name;
	}
	function photosText(n) { return n.toLocaleString('en-US') + (n === 1 ? ' photo' : ' photos'); }

	function show(heading) {
		title.textContent = heading;
		body.textContent = '';
		if (!dialog.open) dialog.showModal();
	}

	// Two or more ticked, but not all: a choice of its own.
	function someShown() { var n = shown().length; return n > 1 && n < datasets.length; }

	// The download follows the checkboxes when they changed since the last time.
	function start() {
		var now = ticks();
		if (now !== lastTicks) {
			lastTicks = now;
			chosen = someShown() ? SHOWN : shown().length === 1 && datasets.length > 1 ? shown()[0].id : '';
		}
		menu();
	}

	function menu() {
		show('Download');
		if (datasets.length > 1) {
			var label = el('label', 'pp-scope', 'What to download');
			var select = el('select');
			select.id = 'pp-scope';
			label.htmlFor = 'pp-scope';
			select.appendChild(new Option('Whole project (' + datasets.length + ' datasets with spots)', ''));
			if (someShown()) select.appendChild(new Option('Selected on the map (' + shown().length + ' datasets)', SHOWN));
			datasets.forEach(function (d) { select.appendChild(new Option(d.name + ' (' + d.spots.toLocaleString('en-US') + ')', d.id)); });
			select.value = chosen;
			select.addEventListener('change', function () { chosen = select.value; formats(); });
			body.appendChild(label);
			body.appendChild(select);
		}
		body.appendChild(el('p', 'pp-note', 'This is too large for one file. Choose fewer datasets or a single one to download the data.')).hidden = true;
		body.appendChild(el('div', 'pp-formats'));
		if (!cfg.signed_in) body.appendChild(el('p', 'pp-hint', 'You will be asked to sign in first.'));
		formats();
	}

	function formats() {
		var box = body.querySelector('.pp-formats');
		var note = body.querySelector('.pp-note');
		var ids = picked().map(function (d) { return d.id; }).join(',');
		box.textContent = '';
		var spots = chosen ? picked().reduce(function (n, d) { return n + d.spots; }, 0) : cfg.spots;
		var tooLarge = picked().length > 1 && spots > MAX_WHOLE;
		note.hidden = !tooLarge;
		FORMATS.forEach(function (f) {
			if (tooLarge && !ANY_SIZE[f[0]]) {
				var off = el('button', null, f[0]);
				off.type = 'button';
				off.disabled = true;
				box.appendChild(off);
				return;
			}
			var a = el('a', null, f[0]);
			a.href = f[1](ids, !chosen);
			// Signed out, every link goes through the sign-in page.
			if (PAGES[f[0]] || !cfg.signed_in) a.target = '_blank';
			box.appendChild(a);
		});
		var n = photoCount();
		var b = el('button', null, 'Photos');
		b.type = 'button';
		b.disabled = !n;
		b.appendChild(el('small', null, n ? photosText(n) : 'none here'));
		b.addEventListener('click', photos);
		box.appendChild(b);
	}

	function back() {
		var b = el('button', 'pp-link', 'Back to formats');
		b.type = 'button';
		b.addEventListener('click', menu);
		return b;
	}

	function photos() {
		if (!cfg.signed_in) return signIn();
		show('Photos');
		body.appendChild(el('p', null, photosText(photoCount()) + ' from ' + scopeName() +
			'. They are packed in the background, and you get an email when the file is ready.'));
		var go = el('button', 'pp-primary', 'Prepare the photos');
		go.type = 'button';
		var say = el('p', 'pp-hint');
		say.setAttribute('role', 'status');
		go.addEventListener('click', function () {
			go.disabled = true;
			say.textContent = 'Starting…';
			create().then(function (uuid) {
				show('Preparing your photos');
				body.appendChild(el('p', null, 'You can keep working or leave this page. The file will be waiting in My Exports.'));
				var a = el('a', 'pp-primary', 'Open My Exports');
				a.href = '/my_exports?new=' + encodeURIComponent(uuid);
				a.target = '_blank';
				body.appendChild(a);
			}, function (e) {
				if (e.signedOut) return signIn();
				go.disabled = false;
				say.textContent = e.message || 'The export could not be started. Please try again.';
			});
		});
		body.appendChild(go);
		body.appendChild(back());
		body.appendChild(say);
	}

	function signIn() {
		show('Sign in to download photos');
		body.appendChild(el('p', null, 'Photos are packed in the background for your account. After signing in you come back to this page.'));
		var a = el('a', 'pp-primary', 'Sign in');
		a.href = '/login.php?uri=' + encodeURIComponent(location.pathname + location.search);
		body.appendChild(a);
		body.appendChild(back());
	}

	function create() {
		var list = picked();
		var scope = { projects: [{ id: cfg.project_id, owner: cfg.owner_pkey }], datasets: [] };
		if (chosen) scope.datasets = list.map(function (d) { return { id: d.id, project_id: cfg.project_id, owner: cfg.owner_pkey }; });
		return fetch('/exportjobs/api.php?action=create', {
			method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({
				recipe: { scope: scope, formats: ['images'], layout: list.length < 2 ? 'merged' : 'split_dataset' },
				summary: (cfg.project_name || 'Untitled project') + (chosen ? ', ' + scopeName() : ''),
				email_on_done: true
			})
		}).then(function (res) {
			return res.json().catch(function () { return {}; }).then(function (j) {
				if (j.ok) return j.uuid;
				var e = new Error(j.error || '');
				e.signedOut = res.status === 401;
				throw e;
			});
		}, function () { throw new Error('No connection. Please try again.'); });
	}

	button.addEventListener('click', start);
	document.getElementById('pp-dialog-close').addEventListener('click', function () { dialog.close(); });
	dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); });
})();
