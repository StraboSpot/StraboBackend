/**
 * File: assets/js/sesar_compare.js
 * Description: "Compare with SESAR" on the IGSN page (samples_igsn.php).
 *              Takes the place of the page's list while it is open and
 *              walks through four steps: choose samples, link IGSNs (and
 *              say which copy is right), settle differences, review. Nothing
 *              is written before "Apply these changes", which hands the
 *              choices to the server; it works through them in the background
 *              (includes/sesar/SesarCompareRun.php) while this page watches.
 *              The server checks every choice again and leaves alone what
 *              changed meanwhile.
 *
 *              Choices are saved while they are made (Claire + Christine,
 *              12-23; includes/sesar/SesarCompareProgress.php lists the
 *              items), so a run can be left and continued. They are filled
 *              in again only where the samples and values are still the
 *              same. A difference kept on purpose ("Change neither") is
 *              then listed apart and not asked again. A section that is
 *              skipped keeps its choices, but nothing in it is applied.
 *
 *              SesarCompare.open({ rows, selected, project, apps,
 *                                  landingBase, onClose(changed) })
 *                rows:     the page's samples {id, name, igsn, places[]}
 *                selected: ids selected in the list
 *                project:  the list's project filter ("app|project") or ''
 *                run:      true = a background run is known: show it at once
 *              Needs assets/js/sesar_ui.js.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */
(function () {
    'use strict';

    var ui = window.SesarUi, esc = ui.esc;
    var box = null, st = null;
    var STEPS = ['Choose samples', 'Link IGSNs', 'Settle differences', 'Review'];
    var WHY = {
        missing:   'There is no record with this IGSN at SESAR. Check it for a typing mistake.',
        gone:      'This IGSN was deactivated at SESAR.',
        'private': 'The record with this IGSN is private, and it is not in your SESAR account.',
        unknown:   'SESAR did not answer when StraboSpot looked up this IGSN. Please compare again later.'
    };

    // Saving: what is not on the server yet, the request under way, and how the last one went.
    var queue = {}, sending = null, timer = null, saved = { state: 'saved', why: '' };

    function keep(item, value) {
        queue[item] = value;
        mark('saving');
        clearTimeout(timer);
        timer = setTimeout(flush, 400);
    }
    /** Sends what waits; resolves when nothing is under way any more (also when saving failed: the choices stay in the queue). */
    function flush() {
        clearTimeout(timer);
        if (sending) return sending.then(function () { return saved.state === 'error' ? null : flush(); });
        if (!Object.keys(queue).length) return Promise.resolve();
        var set = queue;
        queue = {};
        sending = ui.post('/sesar_compare.php', { action: 'save', set: set }).then(function (j) {
            sending = null;
            if (!j.ok) {
                Object.keys(set).forEach(function (k) { if (!has(queue, k)) queue[k] = set[k]; });
                mark('error', j.message);
            } else if (!Object.keys(queue).length) mark('saved');
        });
        return sending;
    }
    function mark(state, why) {
        saved = { state: state, why: why || '' };
        var el = document.getElementById('sc-saved');
        if (el) el.innerHTML = savedText();
    }
    function savedText() {
        if (saved.state === 'saving') return 'Saving your choices\u2026';
        if (saved.state === 'error') {
            return '<span class="sc-unsaved">Your last choices are not saved. ' + esc(saved.why) + '</span> <button type="button" class="si-btn si-quiet sc-small" data-c="resave">Save again</button>';
        }
        return 'Your choices are saved as you go. You can leave this page and continue another time.';
    }

    function pl(n, one, many) { return n + ' ' + (n === 1 ? one : (many || one + 's')); }
    function has(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }
    function projKey(p) { return p.app + '|' + p.project; }
    function projName(p) { return (p.project || '(no name)') + ' (' + st.o.apps[p.app] + ')'; }
    function name(id) { var r = st.by[id]; return (r && r.name) || id; }
    function place(id) {
        return (st.by[id] ? st.by[id].places : []).map(function (p) {
            return '<span class="sc-place">' + esc(st.o.apps[p.app]) + ': ' + esc(p.project || '(no name)') + (p.dataset ? ' &rsaquo; ' + esc(p.dataset) : '') + '</span>';
        }).join('') || '<span class="sc-place">Not in any project</span>';
    }
    /** Whose record it is, when it is not simply the user's own. */
    function owned(r) {
        if (r.at === 'other') return '<span class="sc-place">This record belongs to ' + (r.owner ? '<strong>' + esc(r.owner) + '</strong>' : 'another account') + ' at SESAR, and your SESAR account cannot edit it. You can link to it and copy values from it, but not change it.</span>';
        return r.at === 'own' && r.owner ? '<span class="sc-place">This record belongs to <strong>' + esc(r.owner) + '</strong> at SESAR. Your SESAR account can edit it.</span>' : '';
    }
    function igsnLink(i) { return '<a class="sc-igsn" href="' + esc(st.o.landingBase + i) + '" target="_blank" rel="noopener" title="Open this record at SESAR in a new tab">' + esc(i) + '<span class="sc-out" aria-hidden="true">\u2197\uFE0E</span></a>'; }
    function far(m) { return m === null ? 'no location to compare' : (m >= 1000 ? (m / 1000).toFixed(1) + ' km apart' : m + ' m apart'); }
    function more(list, label) {
        return list.length ? '<details class="sc-more"><summary>' + esc(label || 'Show them') + '</summary><ul>'
            + list.map(function (x) { return '<li>' + x + '</li>'; }).join('') + '</ul></details>' : '';
    }

    // ------------------------------------------------------------------
    // What the scan and the choices add up to
    // ------------------------------------------------------------------
    function scopeIds() {
        if (st.scope === 'sel') return st.o.selected.slice();
        return st.o.rows.filter(function (r) {
            return st.scope === 'all' || r.places.some(function (p) { return 'p:' + projKey(p) === st.scope; });
        }).map(function (r) { return r.id; });
    }

    /** Sorts the scan into the groups of step 2. */
    function group() {
        var inn = {}, byIgsn = {}, g = { done: [], clear: [], pair: [], stuck: [], bad: [], likely: st.scan.likely, none: [] };
        st.ids.forEach(function (id) { inn[id] = true; });
        st.scan.rows.forEach(function (r) { (byIgsn[r.igsn.toUpperCase()] = byIgsn[r.igsn.toUpperCase()] || []).push(r); });
        Object.keys(byIgsn).forEach(function (k) {
            var all = byIgsn[k], mine = all.filter(function (r) { return inn[r.sample_id]; });
            var held = all.filter(function (r) { return r.linked; })[0] || null;
            if (held && mine.indexOf(held) >= 0 && (mine.length === 1 || held.minted || held.busy)) { g.done.push(held); return; }
            if (WHY[all[0].at]) { g.bad = g.bad.concat(mine); return; }
            if (held && (held.minted || held.busy)) { g.stuck.push({ rows: mine, held: held }); return; }
            // settled: the linked copy is among the chosen samples; it keeps the link unless another one is picked
            if (all.length > 1) g.pair.push({ key: k, igsn: all[0].igsn, rows: all, held: held, settled: !!held && mine.indexOf(held) >= 0 });
            else g.clear.push(all[0]);
        });
        var seen = {};
        st.scan.rows.forEach(function (r) { seen[r.sample_id] = true; });
        st.scan.likely.forEach(function (l) { seen[l.sample_id] = true; });
        g.none = st.ids.filter(function (id) { return !seen[id]; });
        return g;
    }

    /** A copy is chosen in advance only when the chosen samples hold exactly one, and no link would move. */
    function prefill() {
        st.off = {}; st.pick = {}; st.add = {}; st.ch = {}; st.kept = {}; st.skip = {}; st.open = {};
        st.g = group();
        st.g.pair.forEach(function (p) {
            var mine = p.rows.filter(function (r) { return st.ids.indexOf(r.sample_id) >= 0; });
            if (p.settled) st.pick[p.key] = p.held.sample_id;
            else if (!p.held && mine.length === 1) st.pick[p.key] = mine[0].sample_id;
        });
        restore();
    }

    /** Fills in the saved choices that still fit what the scan found. */
    function restore() {
        var s = st.saved, taken = {};
        ['clear', 'ask', 'likely', 'both', 'fill'].forEach(function (k) { if (s['skip|' + k]) st.skip[k] = true; });
        st.g.clear.forEach(function (r) { if (s['off|' + r.sample_id] === r.igsn) st.off[r.sample_id] = true; });
        st.g.pair.forEach(function (p) {
            var v = s['pick|' + p.key];
            if (!v || v.held !== heldId(p)) return;   // the link moved since: ask again
            if ((v.id === '' && !p.settled) || p.rows.some(function (r) { return r.sample_id === v.id; })) st.pick[p.key] = v.id;
        });
        st.g.likely.forEach(function (l) {
            var i = s['add|' + l.sample_id];
            if (i && !taken[i] && l.options.some(function (o) { return o.igsn === i; })) { st.add[l.sample_id] = i; taken[i] = true; }
        });
        var each = function (id, diffs) {
            diffs.forEach(function (d) {
                var k = id + '|' + d.field, v = s['ch|' + k];
                if (!v || !d.can || v.ours !== d.ours || v.theirs !== d.theirs || (v.v !== 'l' && d.can.indexOf(v.v) < 0)) return;
                st.ch[k] = v.v;
                if (v.v === 'l') st.kept[k] = true;
            });
        };
        st.scan.rows.forEach(function (r) { each(r.sample_id, r.diffs); });
        st.scan.likely.forEach(function (l) { l.options.forEach(function (o) { if (o.igsn === st.add[l.sample_id]) each(l.sample_id, o.diffs); }); });
    }
    function heldId(p) { return p.held ? p.held.sample_id : ''; }

    /** Every sample that is linked, or will be: {row, isNew, from, add}. */
    function links() {
        var out = st.g.done.map(function (r) { return { row: r }; });
        if (!st.skip.clear) st.g.clear.forEach(function (r) { if (!st.off[r.sample_id]) out.push({ row: r, isNew: true }); });
        st.g.pair.forEach(function (p) {
            if (!p.settled && st.skip.ask) return;
            var r = p.rows.filter(function (x) { return x.sample_id === st.pick[p.key]; })[0];
            if (r) out.push({ row: r, isNew: r !== p.held, from: p.held && r !== p.held ? p.held.sample_id : null });
        });
        if (!st.skip.likely) st.g.likely.forEach(function (l) {
            var o = l.options.filter(function (x) { return x.igsn === st.add[l.sample_id]; })[0];
            if (o) out.push({ row: { sample_id: l.sample_id, igsn: o.igsn, at: 'own', linked: false, link_back: false, diffs: o.diffs }, isNew: true, add: true });
        });
        return out;
    }

    function key(x, d) { return x.row.sample_id + '|' + d.field; }
    /** Which section a difference belongs to: fill (one side is empty), both (two values) or info (cannot be changed from here). */
    function kind(d) {
        if (!d.can) return 'info';
        return (d.theirs === null && d.can === 'o') || (d.ours === null && d.can === 't') ? 'fill' : 'both';
    }
    /** As kind(), but what was kept on purpose before is listed apart. */
    function sect(x, d) { return d.can && st.kept[key(x, d)] ? 'kept' : kind(d); }
    /** The choice: o (use StraboSpot's value), t (use SESAR's), l (change neither) or null (not decided). An empty side is filled, unless changed. */
    function picked(x, d) {
        return has(st.ch, key(x, d)) ? st.ch[key(x, d)] : (kind(d) === 'fill' ? d.can : null);
    }
    /** What will be done: l also for what is undecided or in a skipped section. */
    function choice(x, d) { return !d.can || st.skip[sect(x, d)] ? 'l' : (picked(x, d) || 'l'); }
    function choose(x, d, v) {
        st.ch[key(x, d)] = v;
        keep('ch|' + key(x, d), { v: v, ours: d.ours, theirs: d.theirs });
    }

    function plan() {
        var p = { link: [], add: [], move: [], send: [], back: [], copy: [], keep: [], left: [], jobs: [] };
        links().forEach(function (x) {
            var r = x.row, label = '<strong>' + esc(name(r.sample_id)) + '</strong> ' + igsnLink(r.igsn);
            var side = { o: [], t: [] }, choices = {};
            r.diffs.forEach(function (d) {
                var c = choice(x, d);
                if (c === 'o' || c === 't') { side[c].push(d.label.toLowerCase()); choices[d.field] = { side: c, ours: d.ours, theirs: d.theirs }; }
                else p[d.can && picked(x, d) === 'l' ? 'keep' : 'left'].push(label + ': ' + esc(d.label.toLowerCase()));
            });
            if (x.from) p.move.push(label); else if (x.isNew) p.link.push(label);
            if (x.add) p.add.push(label);
            if (side.o.length) p.send.push(label + ': ' + esc(side.o.join(', ')));
            if (side.t.length) p.copy.push(label + ': ' + esc(side.t.join(', ')));
            var back = r.at === 'own' && !r.link_back && !r.busy;
            if (back) p.back.push(label);
            if (x.isNew || back || side.o.length || side.t.length) {
                p.jobs.push({ sample_id: r.sample_id, igsn: r.igsn, move_from: x.from || '', add: !!x.add, choices: choices });
            }
        });
        return p;
    }

    // ------------------------------------------------------------------
    // Steps
    // ------------------------------------------------------------------
    function head() {
        return '<ul class="si-steps sc-steps">' + STEPS.map(function (t, i) {
            return '<li class="' + (i + 1 < st.step ? 'done' : (i + 1 === st.step ? 'now' : '')) + '">' + t + '</li>';
        }).join('') + '</ul>';
    }
    function nav(back, next, act, off) {
        return '<div class="sc-nav"><button type="button" class="si-btn si-quiet" data-c="back">' + back + '</button>'
            + '<button type="button" class="si-btn" data-c="' + (act || 'next') + '"' + (off ? ' disabled' : '') + '>' + next + '</button></div>'
            + (st.step > 1 ? '<p class="sc-saved" id="sc-saved" aria-live="off">' + savedText() + '</p>' : '');
    }
    /** A section that folds and can be skipped. status: how far it is; skip: false for one with nothing to skip. */
    function section(k, title, status, body, skip) {
        var off = !!st.skip[k], open = has(st.open, k) ? st.open[k] : (skip !== false && !off);
        return '<div class="si-panel sc-sec' + (off ? ' sc-off' : '') + '" data-sec="' + k + '"><details data-d="' + k + '"' + (open ? ' open' : '') + '>'
            + '<summary><h3>' + title + '</h3><span class="sc-state">' + (off ? 'Skipped for now' : status) + '</span></summary>' + body + '</details>'
            + (skip === false ? '' : '<div class="sc-skip">' + (off ? '<span>Nothing in this section will change.</span>' : '')
                + '<button type="button" class="si-btn si-quiet sc-small" data-c="skip" data-k="' + k + '">' + (off ? 'Do this section now' : 'Skip this section for now') + '</button></div>') + '</div>';
    }
    function tick(id, attrs, on, html) {
        return '<div class="sc-tick"><input type="checkbox" id="' + esc(id) + '" ' + attrs + (on ? ' checked' : '') + '><label for="' + esc(id) + '">' + html + '</label></div>';
    }

    function stepChoose() {
        var seen = {}, n = {};
        st.o.rows.forEach(function (r) {
            var mine = {};
            r.places.forEach(function (p) { seen[projKey(p)] = projName(p); mine[projKey(p)] = true; });
            Object.keys(mine).forEach(function (k) { n[k] = (n[k] || 0) + 1; });
        });
        var list = Object.keys(seen).sort(function (a, b) { return seen[a].localeCompare(seen[b], undefined, { numeric: true, sensitivity: 'base' }); });
        var opt = function (v, t) { return '<option value="' + esc(v) + '"' + (st.scope === v ? ' selected' : '') + '>' + esc(t) + '</option>'; };
        return head() + leftHtml() + '<div class="si-panel"><h3>Which samples do you want to compare?</h3>'
            + '<p>StraboSpot looks up the samples you choose in your SESAR account. The next steps show which ones can be linked to a SESAR record, '
            + 'and where StraboSpot and SESAR say different things. You decide what to do about each one, and nothing changes until you apply it at the end.</p>'
            + '<div class="si-filters sc-scope"><select id="sc-scope" aria-label="Samples to compare">'
            + opt('all', 'All my samples (' + st.o.rows.length + ')')
            + (st.o.selected.length ? opt('sel', 'The ' + pl(st.o.selected.length, 'sample') + ' I selected in the list') : '')
            + list.map(function (k) { return opt('p:' + k, seen[k] + ', ' + pl(n[k], 'sample')); }).join('')
            + '</select></div>'
            + (list.length ? '<p class="si-muted">You can also choose one project, to work through fewer samples at a time.'
                + (list.length > 1 ? ' If the same samples are in several projects, choose the project you want to keep using: its copies are then suggested for linking.' : '') + '</p>' : '')
            + (st.error ? '<div class="si-note si-err">' + esc(st.error) + '</div>' : '') + '</div>'
            + nav('Cancel', 'Next');
    }

    /** "Continue where you left off", when an earlier run was not finished. */
    function leftHtml() {
        var a = st.left;
        if (!a) return '';
        var what = a.scope === 'all' ? 'all your samples' : (a.scope === 'sel' ? pl((a.ids || []).length, 'sample') : 'the project ' + esc(projLabel(a.scope.slice(2))));
        return '<div class="si-panel"><h3>Continue where you left off?</h3><p>On ' + esc(new Date(a.saved_at).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }))
            + ' you were at <strong>' + esc(STEPS[a.step - 1]) + '</strong> with ' + what + '. Your choices are saved. StraboSpot reads SESAR again, and asks you again only about values that have changed.</p>'
            + '<div class="si-actions"><button type="button" class="si-btn" data-c="continue">Continue</button><button type="button" class="si-btn si-quiet" data-c="over">Start over</button></div>'
            + '<p class="si-muted sc-tight">Start over forgets the choices you have not applied yet. Differences you kept with "Change neither" stay remembered.</p></div>';
    }
    function projLabel(k) {
        var out = '';
        st.o.rows.some(function (r) { return r.places.some(function (p) { if (projKey(p) !== k) return false; out = projName(p); return true; }); });
        return out || k.slice(k.indexOf('|') + 1);
    }

    /** One card per IGSN that several samples hold, with the project buttons that answer them all. */
    function pairsHtml(pairs, set) {
        var proj = {};
        pairs.forEach(function (p) { p.rows.forEach(function (r) { (st.by[r.sample_id] ? st.by[r.sample_id].places : []).forEach(function (q) { proj[projKey(q)] = projName(q); }); }); });
        return '<div class="si-actions">' + Object.keys(proj).map(function (k) {
            return '<button type="button" class="si-btn si-quiet sc-small" data-c="allfrom" data-v="' + set + '" data-k="' + esc(k) + '">Use all from ' + esc(proj[k]) + '</button>'; }).join('') + '</div>'
            + pairs.map(function (p) {
                var k = st.pick[p.key] || '';
                return '<div class="sc-card"><div class="sc-igsn">' + igsnLink(p.igsn) + (p.rows[0].at === 'other' ? ' <span class="si-pill requested">read-only</span>' : '') + '</div><div class="sc-pick">'
                    + p.rows.map(function (r) {
                        return '<button type="button" data-c="pick" data-k="' + esc(p.key) + '" data-v="' + esc(r.sample_id) + '" aria-pressed="' + (k === r.sample_id) + '"><strong>'
                            + esc(name(r.sample_id)) + '</strong>' + place(r.sample_id) + (r.linked ? '<span class="si-pill managed">Linked now</span>' : '') + '</button>';
                    }).join('') + (p.settled ? '' : '<button type="button" class="sc-leave" data-c="pick" data-k="' + esc(p.key) + '" data-v="" aria-pressed="' + !k + '">' + (p.held ? 'Do not move the link' : 'Decide later') + '</button>') + '</div>'
                    + (p.held && k && k !== p.held.sample_id ? '<p class="sc-fx">The link moves from the other copy to this one.</p>' : '') + '</div>';
            }).join('');
    }

    /** Accounts for every chosen sample: copies share one entry below, so fewer show up than were chosen (Jason 12-17). */
    function chosenLine() {
        var mine = st.scan.rows.filter(function (r) { return st.ids.indexOf(r.sample_id) >= 0; }), n = st.ids.length, seen = {};
        mine.forEach(function (r) { seen[r.igsn.toUpperCase()] = true; });
        var d = Object.keys(seen).length;
        return '<p>You chose ' + pl(n, 'sample') + (mine.length < n ? ', ' + (mine.length ? mine.length + ' of them' : (n === 1 ? '' : 'none of them')) + (n === 1 ? 'without an IGSN' : ' with an IGSN') : '') + '.'
            + (d < mine.length ? ' Some are copies that have the same IGSN, so there ' + (d === 1 ? 'is only 1 IGSN' : 'are ' + d + ' different IGSNs') + '.' : '') + '</p>';
    }

    function stepLink() {
        var g = st.g, h = head(), ask = g.pair.filter(function (p) { return !p.settled; }), settled = g.pair.filter(function (p) { return p.settled; }),
            open = st.skip.ask ? 0 : ask.filter(function (p) { return !p.held && !st.pick[p.key]; }).length;
        h += chosenLine();
        if (st.scan.truncated) h += '<div class="si-note si-err">Your SESAR account has more samples than StraboSpot can read at once, so some may be missing here.</div>';
        if (g.done.length) {
            h += '<div class="si-note si-ok">' + pl(g.done.length, 'sample') + ' already linked to SESAR.'
                + more(g.done.map(function (r) { return esc(name(r.sample_id)) + ' ' + igsnLink(r.igsn) + (r.busy ? ' (another SESAR action is not finished, so it is not compared)' : ''); })) + '</div>';
        }
        if (g.clear.length) {
            h += section('clear', 'Ready to link (' + g.clear.length + ')', g.clear.filter(function (r) { return !st.off[r.sample_id]; }).length + ' of ' + g.clear.length + ' selected',
                '<p>These samples already have an IGSN in StraboSpot, and StraboSpot found the record with that IGSN at SESAR. '
                + 'The two are not linked yet. Once they are, StraboSpot can show you where they differ and help you keep them the same. Deselect any you do not want to link.</p>'
                + g.clear.map(function (r, i) {
                    return tick('sc-l' + i, 'data-off="' + esc(r.sample_id) + '"', !st.off[r.sample_id], '<strong>' + esc(name(r.sample_id)) + '</strong> ' + igsnLink(r.igsn)
                        + place(r.sample_id) + '<span class="sc-place">SESAR record: ' + (r.sesar_name ? esc(r.sesar_name) : '(no name)') + '</span>'
                        + owned(r));
                }).join(''));
        }
        if (ask.length) {
            h += section('ask', 'Which copy is right? (' + ask.length + ')', open ? open + ' still to decide' : 'All decided',
                '<p>These IGSNs are each in more than one of your samples, but a SESAR record can be linked to only one sample. Select the one you want to keep using. The others are not changed or deleted; the IGSN list will show them as "Another copy is linked".</p>'
                + pairsHtml(ask, 'ask'));
        }
        if (settled.length) {
            h += section('settled', settled.length === 1 ? 'Copies that are settled (1)' : 'Copies that are settled (' + settled.length + ')', 'Show them to choose another copy',
                '<p>' + (settled.length === 1 ? 'This IGSN is in ' + settled[0].rows.length + ' of your samples and linked to one of them.' : 'These IGSNs are each in more than one of your samples and linked to one of them.')
                + ' You only need this section if you want to link another copy instead.</p>' + pairsHtml(settled, 'settled'), false);
        }
        if (g.likely.length) {
            h += section('likely', 'Possibly registered already (' + g.likely.length + ')', g.likely.filter(function (l) { return st.add[l.sample_id]; }).length + ' of ' + g.likely.length + ' selected',
                '<p>These samples have no IGSN in StraboSpot, but your SESAR account has a record with the same or a similar name, so they may have been registered at SESAR already. Select a record only if it is the same physical sample. Its IGSN is then added to your sample, and the two are linked.</p>'
                + g.likely.map(function (l, i) {
                    return '<div class="sc-card"><strong>' + esc(name(l.sample_id)) + '</strong>' + place(l.sample_id) + l.options.map(function (o, j) {
                        return tick('sc-a' + i + '-' + j, 'data-add="' + esc(l.sample_id) + '" data-igsn="' + esc(o.igsn) + '"', st.add[l.sample_id] === o.igsn,
                            'At SESAR: <strong>' + esc(o.name) + '</strong> ' + igsnLink(o.igsn) + ' <span class="si-pill ' + (o.same_name && o.distance_m !== null && o.distance_m <= 100 ? 'unmanaged' : 'requested') + '">'
                            + (o.same_name ? 'same name' : 'similar name') + ', ' + far(o.distance_m) + '</span>');
                    }).join('') + '</div>';
                }).join(''));
        }
        if (g.stuck.length) {
            h += '<div class="si-note">' + pl(g.stuck.length, 'IGSN') + ' already linked to another copy of the sample. That link cannot be moved, because the IGSN was registered from that copy or another SESAR action on it is not finished.'
                + more(g.stuck.map(function (s) { return igsnLink(s.held.igsn) + ': linked to ' + esc(name(s.held.sample_id)) + place(s.held.sample_id); })) + '</div>';
        }
        if (g.bad.length) {
            h += '<div class="si-note si-err">' + pl(g.bad.length, 'sample has an IGSN', 'samples have an IGSN') + ' that cannot be linked.'
                + more(g.bad.map(function (r) { return esc(name(r.sample_id)) + ' <span class="sc-igsn">' + esc(r.igsn) + '</span>: ' + esc(WHY[r.at]); })) + '</div>';
        }
        if (g.none.length) {
            h += '<div class="si-note">' + pl(g.none.length, 'sample') + ' with no IGSN and nothing similar in your SESAR account. Use Register IGSNs if you want one.'
                + more(g.none.map(function (id) { return esc(name(id)); })) + '</div>';
        }
        return h + (open ? '<p class="si-muted">' + open + ' still to decide. You can go on; ' + (open === 1 ? 'it stays' : 'those stay') + ' as ' + (open === 1 ? 'it is' : 'they are') + '.</p>' : '') + nav('Back', 'Next');
    }

    function diffHtml(x, d) {
        var c = d.can ? picked(x, d) : 'l', k = esc(key(x, d)), fill = kind(d) === 'fill';
        var side = function (v, who, text) {
            return '<button type="button" data-c="side" data-k="' + k + '" data-v="' + v + '" aria-pressed="' + (c === v) + '"' + (d.can.indexOf(v) < 0 ? ' disabled' : '') + '><small>' + who + '</small>'
                + (text === null ? '<span class="sc-empty">empty</span>' : esc(text)) + '</button>';
        };
        var says = c === 'o' ? (fill ? 'StraboSpot\'s value will be added to the SESAR record.' : 'The SESAR record will be changed to match StraboSpot.')
            : (c === 't' ? (fill ? 'SESAR\'s value will be added to the sample in StraboSpot.' : 'The sample in StraboSpot will be changed to match SESAR.')
                : (c === null ? 'Not decided yet. Nothing changes until you choose.' : (fill ? 'Nothing changes. One side stays empty.' : 'Nothing changes. The two stay different.')));
        return '<div class="sc-diff"><strong>' + esc(d.label) + '</strong><div class="sc-pick">' + side('o', 'StraboSpot', d.ours) + side('t', 'SESAR', d.theirs)
            + (d.can ? '<button type="button" class="sc-leave" data-c="side" data-k="' + k + '" data-v="l" aria-pressed="' + (c === 'l') + '">Change neither</button>' : '') + '</div>'
            + (d.can ? '<p class="' + (c === 'l' || c === null ? 'sc-stay' : 'sc-fx') + '">' + says + '</p>' : '')
            + (d.note ? '<p class="sc-why">' + esc(d.note) + '</p>' : '') + '</div>';
    }

    function stepDiffs() {
        var L = links(), h = head(), n = { both: 0, fill: 0, kept: 0, info: 0 }, cards = { both: '', fill: '', kept: '', info: '' }, todo = 0, copies = 0;
        L.forEach(function (x) {
            Object.keys(n).forEach(function (g) {
                var list = x.row.diffs.filter(function (d) { return sect(x, d) === g; });
                if (!list.length) return;
                n[g] += list.length;
                if (g === 'both') todo += list.filter(function (d) { return picked(x, d) === null; }).length;
                if (g === 'fill') copies += list.filter(function (d) { return picked(x, d) !== 'l'; }).length;
                cards[g] += '<div class="sc-card"><strong>' + esc(name(x.row.sample_id)) + '</strong> ' + igsnLink(x.row.igsn) + place(x.row.sample_id)
                    + list.map(function (d) { return diffHtml(x, d); }).join('') + '</div>';
            });
        });
        var all = function (g, v, t) { return '<button type="button" class="si-btn si-quiet sc-small" data-c="all" data-k="' + g + '" data-v="' + v + '">' + t + '</button>'; };
        if (!n.both && !n.fill && !n.kept && !n.info) {
            return h + '<div class="si-note si-ok">' + (L.length ? 'No differences. These samples and their SESAR records say the same.' : 'No sample is linked, so there is nothing to compare.') + '</div>' + nav('Back', 'Next');
        }
        if (!n.both && !n.fill && n.kept) h += '<div class="si-note si-ok">Nothing new to decide.</div>';
        if (n.both) {
            h += section('both', 'The StraboSpot and SESAR records have differences (' + n.both + ')', todo ? todo + ' still to decide' : 'All decided',
                '<p>Select the sample field that is correct to update the corresponding field in the other sample record. No changes are made until you select an option. '
                + 'To retain both values, select "Change neither". StraboSpot remembers that, and does not ask again unless one of the values changes.</p>'
                + '<div class="si-actions">' + all('both', 'o', 'Use StraboSpot for all') + all('both', 't', 'Use SESAR for all') + all('both', 'l', 'Change neither for all') + '</div>' + cards.both);
        }
        if (n.fill) {
            h += section('fill', 'Only one side has a value (' + n.fill + ')', copies + ' of ' + n.fill + ' will be copied',
                '<p>The value will be copied to the side that is empty. If you do not want that, for example because SESAR records are public, select "Change neither".</p>'
                + '<div class="si-actions">' + all('fill', 'copy', 'Copy all') + all('fill', 'l', 'Change neither for all') + '</div>' + cards.fill);
        }
        if (n.kept) {
            h += section('kept', 'Kept as they are (' + n.kept + ')', 'Decided before', '<p>You selected "Change neither" for these before, and the values are still the same, so there is nothing to decide. You can choose differently here.</p>' + cards.kept, false);
        }
        if (n.info) {
            h += '<div class="si-panel"><h3>Cannot be changed from here (' + n.info + ')</h3><p>These are different too. The reason is given under each one.</p>' + cards.info + '</div>';
        }
        return h + (todo && !st.skip.both ? '<p class="si-muted">' + pl(todo, 'difference') + ' still to decide. You can go on and come back to ' + (todo === 1 ? 'it' : 'them') + ' at any time.</p>' : '') + nav('Back', 'Next');
    }

    function stepReview() {
        var p = plan();
        var line = function (a, one, many, why) {
            return a.length ? '<div class="sc-sum"><b>' + a.length + '</b><div><strong>' + (a.length === 1 ? one : many) + '</strong><div class="si-muted">' + why + '</div>' + more(a) + '</div></div>' : '';
        };
        return head() + '<div class="si-panel"><h3>What will happen</h3>'
            + line(p.link, 'IGSN linked', 'IGSNs linked', 'StraboSpot records that the sample and the SESAR record belong together.')
            + line(p.add, 'IGSN added to a sample', 'IGSNs added to samples', 'Already registered at SESAR, but missing here.')
            + line(p.move, 'link moved to another copy', 'links moved to another copy', 'The copy linked until now stays in its project.')
            + line(p.send, 'SESAR record updated', 'SESAR records updated', 'SESAR records are public, so others will see these values.')
            + line(p.back, 'SESAR record gets a link to StraboSpot', 'SESAR records get a link to StraboSpot', 'It opens the sample\'s StraboSpot page. People who may not see the sample are asked to log in there.')
            + line(p.copy, 'sample updated in StraboSpot', 'samples updated in StraboSpot', 'The old values stay in each sample\'s history.')
            + line(p.keep, 'difference kept', 'differences kept', 'You selected "Change neither". StraboSpot asks again only if one of the values changes.')
            + line(p.left, 'difference left for later', 'differences left for later', 'Not decided yet, in a section you skipped, or not possible to change from here. Both sides stay as they are.')
            + (p.jobs.length ? '' : '<p>Nothing to change.</p>') + '</div>'
            + (p.jobs.length ? mailTick(st.mail) + '<p class="si-muted">Nothing has been changed yet. After you click Apply these changes, StraboSpot works through the samples by itself. You can close the page meanwhile.</p>' : '')
            + (st.error ? '<div class="si-note si-err">' + esc(st.error) + '</div>' : '')
            + (p.jobs.length ? nav('Back', 'Apply these changes', 'apply', st.busy) : nav('Back', 'Back to IGSNs', 'close'));
    }

    function timeLeft(run) {
        if (run.pos < 2) return 'SESAR needs a while for each sample.';
        var min = Math.ceil(run.seconds / run.pos * (run.total - run.pos) / 60);
        return min > 1 ? 'About ' + min + ' minutes left.' : 'About a minute left.';
    }
    function mailTick(on) { return '<div class="sc-mail">' + tick('sc-mail', '', on, 'Email me when it is finished') + '</div>'; }
    function isOpen(run) { return run.status === 'queued' || run.status === 'running'; }

    /** The background run: how far it is, or what came of it. */
    function runView() {
        var run = st.run, n = run.total;
        if (isOpen(run)) {
            return '<div class="si-panel"><h3>' + (run.pos ? run.pos + ' of ' + pl(n, 'sample') + ' done' : 'Working on ' + pl(n, 'sample')) + '</h3><div class="sc-bar"><i style="width:' + Math.round(100 * run.pos / n) + '%"></i></div>'
                + '<p>' + timeLeft(run) + ' You do not have to wait: StraboSpot goes on by itself, also when you close this page or turn off your computer. Come back to this page at any time to see how far it is.</p>'
                + mailTick(run.email)
                + (st.error ? '<div class="si-note si-err">' + esc(st.error) + '</div>' : '')
                + '<div class="sc-nav sc-last"><button type="button" class="si-btn si-quiet" data-c="stop"' + (run.stopping ? ' disabled>Stopping after this sample\u2026' : '>Stop') + '</button>'
                + '<button type="button" class="si-btn" data-c="leave">Back to IGSNs</button></div></div>';
        }
        var t = { linked: 0, sent: 0, copied: 0 }, notes = [], bad = [], left = 0;
        run.items.forEach(function (it) {
            var r = it.result, label = '<strong>' + esc(name(it.id)) + '</strong> ' + igsnLink(it.igsn);
            if (it.ok === null) { left++; return; }
            if (!it.ok) { bad.push('<li>' + label + ': ' + esc(it.message) + '</li>'); return; }
            if (r.linked) t.linked++;
            if (r.sent.length) t.sent++;
            if (r.copied.length) t.copied++;
            r.skipped.forEach(function (k) { notes.push(label + ': ' + esc(k.field) + '. ' + esc(k.why)); });
            r.notes.forEach(function (k) { notes.push(label + ': ' + esc(k)); });
        });
        var h = '<div class="si-note ' + (run.status === 'failed' ? 'si-err' : (bad.length || left ? '' : 'si-ok')) + '"><strong>'
            + (run.status === 'done' ? (bad.length ? 'Finished, with some left over.' : 'All done.') : 'Stopped.') + '</strong> ' + (run.message ? esc(run.message) + ' ' : '') + pl(t.linked, 'IGSN') + ' linked, '
            + pl(t.sent, 'SESAR record') + ' updated, ' + pl(t.copied, 'sample') + ' updated in StraboSpot.' + (left ? ' ' + pl(left, 'sample') + ' not done.' : '') + '</div>';
        if (bad.length) h += '<div class="si-note si-err">' + pl(bad.length, 'sample') + ' could not be done:<ul class="sc-list">' + bad.join('') + '</ul></div>';
        if (notes.length) h += '<div class="si-note">Good to know:<ul class="sc-list">' + notes.map(function (x) { return '<li>' + x + '</li>'; }).join('') + '</ul></div>';
        if (st.error) h += '<div class="si-note si-err">' + esc(st.error) + '</div>';
        return h + '<div class="sc-nav">' + (bad.length + left ? '<button type="button" class="si-btn si-quiet" data-c="again">' + (left ? 'Continue' : 'Try again') + '</button>' : '<span></span>')
            + '<button type="button" class="si-btn" data-c="read">Back to IGSNs</button></div>';
    }

    function draw(top) {
        var f = document.activeElement, sel = null;
        if (f && box.contains(f)) {   // keep the keyboard where it was after a redraw
            sel = f.id ? '#' + CSS.escape(f.id) : ['c', 'k', 'v'].filter(function (k) { return f.hasAttribute('data-' + k); })
                .map(function (k) { return '[data-' + k + '="' + CSS.escape(f.getAttribute('data-' + k)) + '"]'; }).join('');
        }
        box.innerHTML = st.run ? runView() : (st.loading ? (st.o.run ? '<div class="si-panel"><p>One moment…</p></div>' : head() + '<div class="si-panel"><p>Reading your SESAR account. With many samples this can take a minute…</p></div>')
            : [null, stepChoose, stepLink, stepDiffs, stepReview][st.step]());
        if (top) {
            window.scrollTo(0, 0);
        } else if (sel) {
            var t = box.querySelector(sel);
            if (t) t.focus({ preventScroll: true });
        }
    }

    // ------------------------------------------------------------------
    // Moving between steps (the browser's Back button goes one step back)
    // ------------------------------------------------------------------
    /** Remembers the step; choosing samples again (step 1) leaves it as it was. */
    function at() {
        if (st.step > 1) keep('at', { scope: st.scope, ids: st.scope === 'sel' ? st.ids : null, step: st.step });
    }
    /** Nothing is left to continue; skipped sections are asked again next time. */
    function finished() {
        keep('at', null);
        Object.keys(st.skip).forEach(function (k) { if (st.skip[k]) keep('skip|' + k, null); });
    }
    function go(step) {
        st.step = step;
        st.error = null;
        at();
        window.history.pushState({ sesarCompare: step }, '');
        draw(true);
    }
    window.addEventListener('popstate', function (e) {
        if (!st) return;
        var to = e.state && e.state.sesarCompare;
        if (st.run || !to || (to > 1 && !st.scan)) { close(); return; }
        st.step = to;
        st.loading = false;
        st.seq++;
        at();
        draw(true);
    });
    window.addEventListener('pagehide', function () {   // choices of the last moment
        if (!Object.keys(queue).length) return;
        fetch('/sesar_compare.php', { method: 'POST', credentials: 'same-origin', keepalive: true,
            headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'save', set: queue }) }).catch(function () {});
    });
    window.addEventListener('beforeunload', function (e) {
        if (st && saved.state === 'error') { e.preventDefault(); e.returnValue = ''; }
    });

    function close() {
        var changed = st.changed, cb = st.o.onClose;
        clearTimeout(st.poll);
        st = null;
        box.innerHTML = '';
        flush().then(function () { cb(changed); });   // cb may load the page again
    }

    /** @param {number} [to] the step to go on to (continuing an earlier run) */
    function scan(to) {
        var ids = scopeIds(), seq = ++st.seq;
        st.loading = true;
        st.error = null;
        draw(true);
        flush().then(function () { return ui.post('/sesar_compare.php', { action: 'scan', sample_ids: ids }); }).then(function (j) {
            if (!st || seq !== st.seq) return;
            st.loading = false;
            if (!j.ok) { st.error = j.message || 'Something went wrong.'; draw(true); return; }
            st.scan = j.scan;
            st.ids = ids;
            st.saved = Object.assign({}, j.saved, queue);   // queue: what could not be saved
            st.left = null;
            prefill();
            go(2);
            while (to && st.step < to) go(st.step + 1);
        });
    }

    /** Shows a run and keeps looking at it while it is open. */
    function watch(run) {
        var old = st.run;
        st.run = run;
        st.changed = true;   // the list behind this page is out of date
        // Only when something changed: a redraw is read aloud and moves the keyboard.
        if (!old || old.uuid !== run.uuid || old.status !== run.status || old.pos !== run.pos || old.stopping !== run.stopping) draw(!old || old.status !== run.status);
        clearTimeout(st.poll);
        if (!isOpen(run)) return;
        var mine = st;
        st.poll = setTimeout(function () {
            ui.post('/sesar_compare.php', { action: 'run' }).then(function (j) {
                if (st !== mine || st.run !== run) return;
                if (j.ok && !j.run) { leave(); return; }   // read and closed in another tab
                watch(j.ok ? j.run : Object.assign({}, run));   // no answer: look again
            });
        }, 3000);
    }
    /** start / retry / stop: the answer is the run, or why not. */
    function order(body) {
        var mine = st;
        st.error = null;
        flush().then(function () { return ui.post('/sesar_compare.php', body); }).then(function (j) {
            if (st !== mine) return;
            st.busy = false;
            if (j.ok && j.run) { watch(j.run); return; }
            st.error = j.message || 'Something went wrong.';
            draw();
        });
    }
    function leave() { window.history.go(-st.step); }

    function pick(p, id) {
        st.pick[p.key] = id;
        keep('pick|' + p.key, { id: id, held: heldId(p) });
    }
    /** Choosing something in a skipped section takes the section up again. */
    function unskip(el) {
        var s = el.closest('[data-sec]'), k = s && s.getAttribute('data-sec');
        if (k && st.skip[k]) { st.skip[k] = false; keep('skip|' + k, null); }
    }

    function onClick(e) {
        var b = e.target.closest('[data-c]');
        if (!b || b.disabled || !st) return;
        var c = b.getAttribute('data-c'), k = b.getAttribute('data-k'), v = b.getAttribute('data-v');
        if (c === 'back') { window.history.back(); return; }
        if (c === 'close') { finished(); leave(); return; }
        if (c === 'leave') { leave(); return; }
        if (c === 'read') { ui.post('/sesar_compare.php', { action: 'seen' }).then(function () { if (st) leave(); }); return; }
        if (c === 'next') { if (st.step === 1) scan(); else go(st.step + 1); return; }
        if (c === 'resave') { mark('saving'); flush(); return; }
        if (c === 'continue') {
            st.scope = st.left.scope;
            if (st.scope === 'sel') st.o.selected = (st.left.ids || []).filter(function (id) { return !!st.by[id]; });
            if (!scopeIds().length) { st.scope = 'all'; st.left = null; st.error = 'The samples from last time are not in your list any more. Please choose again.'; draw(true); return; }
            scan(Math.min(4, Math.max(2, st.left.step | 0)));
            return;
        }
        if (c === 'over') {
            queue = {};
            ui.post('/sesar_compare.php', { action: 'clear' }).then(function (j) {
                if (!st) return;
                if (j.ok) st.left = null; else st.error = j.message;
                draw();
            });
            return;
        }
        if (c === 'skip') {
            st.skip[k] = !st.skip[k];
            st.open[k] = !st.skip[k];
            keep('skip|' + k, st.skip[k] || null);
            draw();
            return;
        }
        if (c === 'apply') { st.busy = true; order({ action: 'start', jobs: plan().jobs, email: st.mail }); draw(); return; }
        if (c === 'again') { order({ action: 'retry' }); return; }
        if (c === 'stop') { order({ action: 'stop' }); return; }
        unskip(b);
        if (c === 'pick') pick(st.g.pair.filter(function (p) { return p.key === k; })[0], v);
        if (c === 'allfrom') {
            st.g.pair.forEach(function (p) {
                if (p.settled !== (v === 'settled')) return;
                var r = p.rows.filter(function (x) { return (st.by[x.sample_id] ? st.by[x.sample_id].places : []).some(function (q) { return projKey(q) === k; }); });
                if (r.length === 1) pick(p, r[0].sample_id);   // two copies in one project: still to decide
            });
        }
        if (c === 'side') links().forEach(function (x) { x.row.diffs.forEach(function (d) { if (key(x, d) === k) choose(x, d, v); }); });
        if (c === 'all') {
            links().forEach(function (x) { x.row.diffs.forEach(function (d) {
                var to = v === 'copy' ? d.can : v;
                if (sect(x, d) === k && (to === 'l' || (d.can.indexOf(to) >= 0 && (to === 'o' ? d.ours : d.theirs) !== null))) choose(x, d, to);
            }); });
        }
        draw();
    }

    function onChange(e) {
        var t = e.target, id;
        if (t.id === 'sc-mail') {
            st.mail = t.checked;
            if (st.run) { st.run.email = t.checked; ui.post('/sesar_compare.php', { action: 'email', on: t.checked }); }
        }
        else if (t.id === 'sc-scope') { st.scope = t.value; st.scan = null; }
        else if (t.hasAttribute('data-off')) {
            unskip(t);
            id = t.getAttribute('data-off');
            if (t.checked) delete st.off[id]; else st.off[id] = true;
            keep('off|' + id, t.checked ? null : st.g.clear.filter(function (r) { return r.sample_id === id; })[0].igsn);
        }
        else if (t.hasAttribute('data-add')) {
            unskip(t);
            id = t.getAttribute('data-add');
            var igsn = t.getAttribute('data-igsn');
            Object.keys(st.add).forEach(function (o) { if (st.add[o] === igsn) { delete st.add[o]; keep('add|' + o, null); } });   // one IGSN, one sample
            if (t.checked) st.add[id] = igsn; else delete st.add[id];
            keep('add|' + id, t.checked ? igsn : null);
        } else return;
        draw();
    }

    function open(o) {
        if (!box) {
            box = document.getElementById('si-cmp');
            box.addEventListener('click', onClick);
            box.addEventListener('change', onChange);
            box.addEventListener('toggle', function (e) { if (st && st.open && e.target.hasAttribute('data-d')) st.open[e.target.getAttribute('data-d')] = e.target.open; }, true);
        }
        st = { o: o, by: {}, step: 1, seq: 0, scope: o.selected.length ? 'sel' : (o.project ? 'p:' + o.project : 'all'), scan: null, run: null, changed: false, left: null, skip: {}, open: {}, mail: true, loading: !!o.run };
        o.rows.forEach(function (r) { st.by[r.id] = r; });
        go(1);
        var mine = st;
        flush().then(function () { return ui.post('/sesar_compare.php', { action: 'left' }); }).then(function (j) {
            if (st !== mine) return;
            if (j.ok && j.run) { st.loading = false; watch(j.run); return; }
            if (o.run) st.loading = false; else if (st.step !== 1 || st.loading || st.scan) return;
            if (j.ok) st.left = j.left;
            draw();
        });
    }

    window.SesarCompare = { open: open };
})();
