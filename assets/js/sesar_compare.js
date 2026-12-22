/**
 * File: assets/js/sesar_compare.js
 * Description: "Compare with SESAR" on the IGSN page (samples_igsn.php).
 *              Takes the place of the page's list while it is open and
 *              walks through four steps: choose samples, link IGSNs (and
 *              say which copy is right), settle differences, review. Nothing
 *              is written before "Apply these changes", which sends one
 *              sample per call to /sesar_compare.php. The server checks
 *              every choice again and leaves alone what changed meanwhile.
 *
 *              SesarCompare.open({ rows, selected, project, apps,
 *                                  landingBase, onClose(changed) })
 *                rows:     the page's samples {id, name, igsn, places[]}
 *                selected: ids selected in the list
 *                project:  the list's project filter ("app|project") or ''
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
    function igsnLink(i) { return '<a class="sc-igsn" href="' + esc(st.o.landingBase + i) + '" target="_blank" rel="noopener">' + esc(i) + '</a>'; }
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
        st.off = {}; st.pick = {}; st.add = {}; st.ch = {};
        st.g = group();
        st.g.pair.forEach(function (p) {
            var mine = p.rows.filter(function (r) { return st.ids.indexOf(r.sample_id) >= 0; });
            if (p.settled) st.pick[p.key] = p.held.sample_id;
            else if (!p.held && mine.length === 1) st.pick[p.key] = mine[0].sample_id;
        });
    }

    /** Every sample that is linked, or will be: {row, isNew, from, add}. */
    function links() {
        var out = st.g.done.map(function (r) { return { row: r }; });
        st.g.clear.forEach(function (r) { if (!st.off[r.sample_id]) out.push({ row: r, isNew: true }); });
        st.g.pair.forEach(function (p) {
            var r = p.rows.filter(function (x) { return x.sample_id === st.pick[p.key]; })[0];
            if (r) out.push({ row: r, isNew: r !== p.held, from: p.held && r !== p.held ? p.held.sample_id : null });
        });
        st.g.likely.forEach(function (l) {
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
    /** The choice: o (use StraboSpot's value), t (use SESAR's) or l (change neither). An empty side is filled, unless changed. */
    function choice(x, d) {
        if (!d.can) return 'l';
        return has(st.ch, key(x, d)) ? st.ch[key(x, d)] : (kind(d) === 'fill' ? d.can : 'l');
    }

    function plan() {
        var p = { link: [], add: [], move: [], send: [], back: [], copy: [], left: [], jobs: [] };
        links().forEach(function (x) {
            var r = x.row, label = '<strong>' + esc(name(r.sample_id)) + '</strong> ' + igsnLink(r.igsn);
            var side = { o: [], t: [] }, left = [], choices = {};
            r.diffs.forEach(function (d) {
                var c = choice(x, d);
                if (c === 'o' || c === 't') { side[c].push(d.label.toLowerCase()); choices[d.field] = { side: c, ours: d.ours, theirs: d.theirs }; }
                else left.push(d.label.toLowerCase());
            });
            if (x.from) p.move.push(label); else if (x.isNew) p.link.push(label);
            if (x.add) p.add.push(label);
            if (side.o.length) p.send.push(label + ': ' + esc(side.o.join(', ')));
            if (side.t.length) p.copy.push(label + ': ' + esc(side.t.join(', ')));
            left.forEach(function (f) { p.left.push(label + ': ' + esc(f)); });
            var back = r.at === 'own' && !r.link_back && !r.busy;
            if (back) p.back.push(label);
            if (x.isNew || back || side.o.length || side.t.length) {
                p.jobs.push({ id: r.sample_id, label: label,
                    body: { action: 'apply', sample_id: r.sample_id, igsn: r.igsn, move_from: x.from || '', add: !!x.add, choices: choices } });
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
            + '<button type="button" class="si-btn" data-c="' + (act || 'next') + '"' + (off ? ' disabled' : '') + '>' + next + '</button></div>';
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
        return head() + '<div class="si-panel"><h3>Which samples do you want to compare?</h3>'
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
        var g = st.g, h = head(), open = g.pair.filter(function (p) { return !p.held && !st.pick[p.key]; }).length,
            ask = g.pair.filter(function (p) { return !p.settled; }), settled = g.pair.filter(function (p) { return p.settled; });
        h += chosenLine();
        if (st.scan.truncated) h += '<div class="si-note si-err">Your SESAR account has more samples than StraboSpot can read at once, so some may be missing here.</div>';
        if (g.done.length) {
            h += '<div class="si-note si-ok">' + pl(g.done.length, 'sample') + ' already linked to SESAR.'
                + more(g.done.map(function (r) { return esc(name(r.sample_id)) + ' ' + igsnLink(r.igsn) + (r.busy ? ' (another SESAR action is not finished, so it is not compared)' : ''); })) + '</div>';
        }
        if (g.clear.length) {
            h += '<div class="si-panel"><h3>Ready to link (' + g.clear.length + ')</h3><p>These samples already have an IGSN in StraboSpot, and StraboSpot found the record with that IGSN at SESAR. '
                + 'The two are not linked yet. Once they are, StraboSpot can show you where they differ and help you keep them the same. Deselect any you do not want to link.</p>'
                + g.clear.map(function (r, i) {
                    return tick('sc-l' + i, 'data-off="' + esc(r.sample_id) + '"', !st.off[r.sample_id], '<strong>' + esc(name(r.sample_id)) + '</strong> <span class="sc-igsn">' + esc(r.igsn) + '</span>'
                        + place(r.sample_id) + '<span class="sc-place">SESAR record: ' + (r.sesar_name ? esc(r.sesar_name) : '(no name)') + '</span>'
                        + owned(r));
                }).join('') + '</div>';
        }
        if (ask.length) {
            h += '<div class="si-panel"><h3>Which copy is right? (' + ask.length + ')</h3>'
                + '<p>These IGSNs are each in more than one of your samples, but a SESAR record can be linked to only one sample. Select the one you want to keep using. The others are not changed or deleted; the IGSN list will show them as "Another copy is linked".</p>'
                + pairsHtml(ask, 'ask') + '</div>';
        }
        if (settled.length) {
            h += '<div class="si-panel"><details class="sc-more" data-d="settled"' + (st.unfolded ? ' open' : '') + '><summary>'
                + (settled.length === 1 ? '1 IGSN is in ' + settled[0].rows.length + ' of your samples and linked to one of them.' : settled.length + ' IGSNs are each in more than one of your samples and linked to one of them.')
                + ' Show them to choose another copy.</summary>' + pairsHtml(settled, 'settled') + '</details></div>';
        }
        if (g.likely.length) {
            h += '<div class="si-panel"><h3>Possibly registered already (' + g.likely.length + ')</h3>'
                + '<p>These samples have no IGSN in StraboSpot, but your SESAR account has a record with the same or a similar name, so they may have been registered at SESAR already. Select a record only if it is the same physical sample. Its IGSN is then added to your sample, and the two are linked.</p>'
                + g.likely.map(function (l, i) {
                    return '<div class="sc-card"><strong>' + esc(name(l.sample_id)) + '</strong>' + place(l.sample_id) + l.options.map(function (o, j) {
                        return tick('sc-a' + i + '-' + j, 'data-add="' + esc(l.sample_id) + '" data-igsn="' + esc(o.igsn) + '"', st.add[l.sample_id] === o.igsn,
                            'At SESAR: <strong>' + esc(o.name) + '</strong> <span class="sc-igsn">' + esc(o.igsn) + '</span> <span class="si-pill ' + (o.same_name && o.distance_m !== null && o.distance_m <= 100 ? 'unmanaged' : 'requested') + '">'
                            + (o.same_name ? 'same name' : 'similar name') + ', ' + far(o.distance_m) + '</span>');
                    }).join('') + '</div>';
                }).join('') + '</div>';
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
        var c = choice(x, d), k = esc(key(x, d)), fill = kind(d) === 'fill';
        var side = function (v, who, text) {
            return '<button type="button" data-c="side" data-k="' + k + '" data-v="' + v + '" aria-pressed="' + (c === v) + '"' + (d.can.indexOf(v) < 0 ? ' disabled' : '') + '><small>' + who + '</small>'
                + (text === null ? '<span class="sc-empty">empty</span>' : esc(text)) + '</button>';
        };
        var says = c === 'o' ? (fill ? 'StraboSpot\'s value will be added to the SESAR record.' : 'The SESAR record will be changed to match StraboSpot.')
            : (c === 't' ? (fill ? 'SESAR\'s value will be added to the sample in StraboSpot.' : 'The sample in StraboSpot will be changed to match SESAR.')
                : (fill ? 'Nothing changes. One side stays empty.' : 'Nothing changes. The two stay different.'));
        return '<div class="sc-diff"><strong>' + esc(d.label) + '</strong><div class="sc-pick">' + side('o', 'StraboSpot', d.ours) + side('t', 'SESAR', d.theirs)
            + (d.can ? '<button type="button" class="sc-leave" data-c="side" data-k="' + k + '" data-v="l" aria-pressed="' + (c === 'l') + '">Change neither</button>' : '') + '</div>'
            + (d.can ? '<p class="' + (c === 'l' ? 'sc-stay' : 'sc-fx') + '">' + says + '</p>' : '')
            + (d.note ? '<p class="sc-why">' + esc(d.note) + '</p>' : '') + '</div>';
    }

    function stepDiffs() {
        var L = links(), h = head(), n = { both: 0, fill: 0, info: 0 }, cards = { both: '', fill: '', info: '' }, stay = 0;
        L.forEach(function (x) {
            ['both', 'fill', 'info'].forEach(function (g) {
                var list = x.row.diffs.filter(function (d) { return kind(d) === g; });
                if (!list.length) return;
                n[g] += list.length;
                if (g === 'both') stay += list.filter(function (d) { return choice(x, d) === 'l'; }).length;
                cards[g] += '<div class="sc-card"><strong>' + esc(name(x.row.sample_id)) + '</strong> ' + igsnLink(x.row.igsn) + place(x.row.sample_id)
                    + list.map(function (d) { return diffHtml(x, d); }).join('') + '</div>';
            });
        });
        var all = function (g, v, t) { return '<button type="button" class="si-btn si-quiet sc-small" data-c="all" data-k="' + g + '" data-v="' + v + '">' + t + '</button>'; };
        if (!n.both && !n.fill && !n.info) {
            return h + '<div class="si-note si-ok">' + (L.length ? 'No differences. These samples and their SESAR records say the same.' : 'No sample is linked, so there is nothing to compare.') + '</div>' + nav('Back', 'Next');
        }
        h += '<p>Your samples in StraboSpot and their records at SESAR should normally say the same. Here is everything where they do not.</p>';
        if (n.both) {
            h += '<div class="si-panel"><h3>The two sides say different things (' + n.both + ')</h3>'
                + '<p>Select the value that is right, and it replaces the one on the other side. StraboSpot cannot tell which is right, so nothing changes until you choose. '
                + 'You can also keep a difference on purpose: select "Change neither".</p>'
                + '<div class="si-actions">' + all('both', 'o', 'Use StraboSpot for all') + all('both', 't', 'Use SESAR for all') + all('both', 'l', 'Change neither for all') + '</div>' + cards.both + '</div>';
        }
        if (n.fill) {
            h += '<div class="si-panel"><h3>Only one side has a value (' + n.fill + ')</h3>'
                + '<p>The value will be copied to the side that is empty. If you do not want that, for example because SESAR records are public, select "Change neither".</p>'
                + '<div class="si-actions">' + all('fill', 'copy', 'Copy all') + all('fill', 'l', 'Change neither for all') + '</div>' + cards.fill + '</div>';
        }
        if (n.info) {
            h += '<div class="si-panel"><h3>Cannot be changed from here (' + n.info + ')</h3><p>These are different too. The reason is given under each one.</p>' + cards.info + '</div>';
        }
        return h + (stay ? '<p class="si-muted">' + pl(stay, 'difference stays as it is', 'differences stay as they are') + ', because "Change neither" is selected. You can go on and compare again at any time.</p>' : '') + nav('Back', 'Next');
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
            + line(p.left, 'difference stays', 'differences stay', 'StraboSpot and SESAR keep their own values. You can compare again at any time.')
            + (p.jobs.length ? '' : '<p>Nothing to change.</p>') + '</div>'
            + (p.jobs.length ? '<p class="si-muted">Nothing has been changed yet.</p>' : '')
            + (p.jobs.length ? nav('Back', 'Apply these changes', 'apply') : nav('Back', 'Back to IGSNs', 'close'));
    }

    function runView() {
        var run = st.run, n = run.jobs.length;
        if (run.on) {
            return '<div class="si-panel"><h3>Sample ' + Math.min(run.pos + 1, n) + ' of ' + n + '</h3><div class="sc-bar"><i style="width:' + Math.round(100 * run.pos / n) + '%"></i></div>'
                + '<p>Please keep this page open.</p><button type="button" class="si-btn si-quiet" data-c="stop"' + (run.stop ? ' disabled>Stopping…' : '>Stop') + '</button></div>';
        }
        var t = { linked: 0, sent: 0, copied: 0 }, notes = [];
        run.ok.forEach(function (j) {
            var r = j.result;
            if (r.linked) t.linked++;
            if (r.sent.length) t.sent++;
            if (r.copied.length) t.copied++;
            r.skipped.forEach(function (k) { notes.push(j.label + ': ' + esc(k.field) + '. ' + esc(k.why)); });
            r.notes.forEach(function (k) { notes.push(j.label + ': ' + esc(k)); });
        });
        var left = n - run.ok.length - run.bad.length;
        var h = '<div class="si-note ' + (run.bad.length ? '' : 'si-ok') + '"><strong>' + (left ? 'Stopped.' : (run.bad.length ? 'Finished, with some left over.' : 'All done.')) + '</strong> ' + pl(t.linked, 'IGSN') + ' linked, '
            + pl(t.sent, 'SESAR record') + ' updated, ' + pl(t.copied, 'sample') + ' updated in StraboSpot.' + (left ? ' ' + pl(left, 'sample') + ' not done.' : '') + '</div>';
        if (run.bad.length) h += '<div class="si-note si-err">' + pl(run.bad.length, 'sample') + ' could not be done:<ul class="sc-list">' + run.bad.map(function (j) { return '<li>' + j.label + ': ' + esc(j.message) + '</li>'; }).join('') + '</ul></div>';
        if (notes.length) h += '<div class="si-note">Good to know:<ul class="sc-list">' + notes.map(function (x) { return '<li>' + x + '</li>'; }).join('') + '</ul></div>';
        return h + '<div class="sc-nav">' + (run.bad.length + left ? '<button type="button" class="si-btn si-quiet" data-c="again">' + (left ? 'Continue' : 'Try again') + '</button>' : '<span></span>')
            + '<button type="button" class="si-btn" data-c="close">Back to IGSNs</button></div>';
    }

    function draw(top) {
        var f = document.activeElement, sel = null;
        if (f && box.contains(f)) {   // keep the keyboard where it was after a redraw
            sel = f.id ? '#' + CSS.escape(f.id) : ['c', 'k', 'v'].filter(function (k) { return f.hasAttribute('data-' + k); })
                .map(function (k) { return '[data-' + k + '="' + CSS.escape(f.getAttribute('data-' + k)) + '"]'; }).join('');
        }
        box.innerHTML = st.run ? runView() : (st.loading ? head() + '<div class="si-panel"><p>Reading your SESAR account. With many samples this can take a minute…</p></div>'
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
    function go(step) {
        st.step = step;
        window.history.pushState({ sesarCompare: step }, '');
        draw(true);
    }
    window.addEventListener('popstate', function (e) {
        if (!st) return;
        if (st.run && st.run.on) { window.history.pushState({ sesarCompare: st.step }, ''); return; }
        var to = e.state && e.state.sesarCompare;
        if (st.run || !to || (to > 1 && !st.scan)) { close(); return; }
        st.step = to;
        st.loading = false;
        st.seq++;
        draw(true);
    });
    window.addEventListener('beforeunload', function (e) {
        if (st && st.run && st.run.on) { e.preventDefault(); e.returnValue = ''; }
    });

    function close() {
        var changed = st.changed, cb = st.o.onClose;
        st = null;
        box.innerHTML = '';
        cb(changed);
    }

    function scan() {
        var ids = scopeIds(), seq = ++st.seq;
        st.loading = true;
        st.error = null;
        draw(true);
        ui.post('/sesar_compare.php', { action: 'scan', sample_ids: ids }).then(function (j) {
            if (!st || seq !== st.seq) return;
            st.loading = false;
            if (!j.ok) { st.error = j.message || 'Something went wrong.'; draw(true); return; }
            st.scan = j.scan;
            st.ids = ids;
            prefill();
            go(2);
        });
    }

    function start(jobs) {
        st.run = { jobs: jobs, pos: 0, ok: st.run ? st.run.ok : [], bad: [], on: true, stop: false };
        st.run.base = st.run.ok.length;
        next();
    }
    function next() {
        var run = st.run;
        if (run.stop || run.pos >= run.jobs.length) {
            run.on = false;
            run.rest = run.jobs.slice(run.pos);
            run.jobs = run.ok.concat(run.bad, run.rest);   // totals over every round
            draw(true);
            return;
        }
        draw(run.pos === 0);
        var job = run.jobs[run.pos];
        ui.post('/sesar_compare.php', job.body).then(function (j) {
            if (j.ok) { job.result = j.result; run.ok.push(job); st.changed = true; }
            else { job.message = j.message || 'Failed.'; run.bad.push(job); }
            run.pos++;
            if (ui.notConnected(j)) run.stop = true;   // every further sample would fail the same way
            next();
        });
    }

    function onClick(e) {
        var b = e.target.closest('[data-c]');
        if (!b || b.disabled || !st) return;
        var c = b.getAttribute('data-c'), k = b.getAttribute('data-k'), v = b.getAttribute('data-v');
        if (c === 'back') { window.history.back(); return; }
        if (c === 'close') { window.history.go(-st.step); return; }
        if (c === 'next') { if (st.step === 1) scan(); else go(st.step + 1); return; }
        if (c === 'apply') { start(plan().jobs); return; }
        if (c === 'again') { start(st.run.bad.concat(st.run.rest)); return; }
        if (c === 'stop') st.run.stop = true;
        if (c === 'pick') st.pick[k] = v;
        if (c === 'allfrom') {
            st.g.pair.forEach(function (p) {
                if (p.settled !== (v === 'settled')) return;
                var r = p.rows.filter(function (x) { return (st.by[x.sample_id] ? st.by[x.sample_id].places : []).some(function (q) { return projKey(q) === k; }); });
                if (r.length === 1) st.pick[p.key] = r[0].sample_id;   // two copies in one project: still to decide
            });
        }
        if (c === 'side') st.ch[k] = v;
        if (c === 'all') {
            links().forEach(function (x) { x.row.diffs.forEach(function (d) {
                var to = v === 'copy' ? d.can : v;
                if (kind(d) === k && (to === 'l' || (d.can.indexOf(to) >= 0 && (to === 'o' ? d.ours : d.theirs) !== null))) st.ch[key(x, d)] = to;
            }); });
        }
        draw();
    }

    function onChange(e) {
        var t = e.target, id;
        if (t.id === 'sc-scope') { st.scope = t.value; st.scan = null; }
        else if (t.hasAttribute('data-off')) { id = t.getAttribute('data-off'); if (t.checked) delete st.off[id]; else st.off[id] = true; }
        else if (t.hasAttribute('data-add')) {
            id = t.getAttribute('data-add');
            var igsn = t.getAttribute('data-igsn');
            Object.keys(st.add).forEach(function (o) { if (st.add[o] === igsn) delete st.add[o]; });   // one IGSN, one sample
            if (t.checked) st.add[id] = igsn; else delete st.add[id];
        } else return;
        draw();
    }

    function open(o) {
        if (!box) {
            box = document.getElementById('si-cmp');
            box.addEventListener('click', onClick);
            box.addEventListener('change', onChange);
            box.addEventListener('toggle', function (e) { if (st && e.target.getAttribute('data-d') === 'settled') st.unfolded = e.target.open; }, true);
        }
        st = { o: o, by: {}, step: 1, seq: 0, scope: o.selected.length ? 'sel' : (o.project ? 'p:' + o.project : 'all'), scan: null, run: null, changed: false };
        o.rows.forEach(function (r) { st.by[r.id] = r; });
        go(1);
    }

    window.SesarCompare = { open: open };
})();
