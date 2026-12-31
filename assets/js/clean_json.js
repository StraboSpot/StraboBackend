/**
 * File: assets/js/clean_json.js
 * Description: For the older map pages and Micro viewers, which build their panels
 *              as HTML text. Everything they load with jQuery as JSON passes through
 *              StraboClean.data() on the way in, so text a person typed stays text.
 *              Load it right after jQuery. Running it twice changes nothing more.
 *
 *  - a "<" that would start a tag becomes &lt; ("<5 cm" stays as it is, and so do
 *    the plain formatting tags <i> <b> <sub> <sup>, used in some Micro names)
 *  - ids, which go into onclick="...", keep letters, digits and . _ - only
 *  - web addresses and file names lose what could end an attribute or run a script
 *
 * @package    StraboSpot Web Site
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */
(function (global) {
	'use strict';

	var IDS = /^(id|ids|spots|features|pkey|uuid|.*_ids?|.*[a-z]I[dD]s?|tagid|spotid|datasetid|projectid|imageid)$/;
	var LINKS = /^(url|link|href|website|fileName|filename|imagePath|path)$/;

	function text(s) {
		return s.replace(/<(?!\/?(?:i|b|sub|sup)>)(?=[a-z\/!?])/gi, '&lt;');
	}
	function address(s) {
		s = text(s).replace(/"/g, '&quot;').replace(/'/g, '&#39;');
		return /^[\s\u0000-\u001f]*(javascript|vbscript|data)\s*:/i.test(s.replace(/[\t\r\n]/g, '')) ? '#' : s;
	}

	function data(v, key, inIds) {
		if (typeof v === 'string') {
			if (inIds) return v.replace(/[^\w.\-]/g, '');
			return LINKS.test(key || '') ? address(v) : text(v);
		}
		if (v === null || typeof v !== 'object') return v;
		if (Array.isArray(v)) return v.map(function (x) { return data(x, key, inIds && (x === null || typeof x !== 'object')); });
		var out = {};
		Object.keys(v).forEach(function (k) {
			// {spots: {"123": [ids]}}: a number as a key goes on with what its parent holds
			var ids = IDS.test(k) || (/^\d+$/.test(k) && IDS.test(key || ''));
			out[text(k)] = data(v[k], /^\d+$/.test(k) ? key : k, ids);
		});
		return out;
	}

	global.StraboClean = { data: data, text: text };
	if (global.jQuery) global.jQuery.ajaxSetup({ converters: { 'text json': function (t) { return data(JSON.parse(t)); } } });
})(window);
