<?php
/**
 * File: includes/html_out.php
 * Description: Text on its way into a page. Loaded by db.php, so every page has it.
 *              Whatever a person typed (names, notes, addresses) goes through one of these.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

if (!function_exists('strabo_h')) {

	/** Text between tags or inside a quoted attribute. */
	function strabo_h($v) {
		if (is_array($v) || (is_object($v) && !method_exists($v, '__toString'))) return '';
		return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	/** Text inside a quoted JavaScript string, in a script block or in an onclick: 'strabo_js($name)'. */
	function strabo_js($v) {
		if (is_array($v) || (is_object($v) && !method_exists($v, '__toString'))) return '';
		return substr(json_encode((string)$v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
	}

	/**
	 * A whole decoded project, for a page that only shows it: every text escaped, plain
	 * formatting (<i>, <b>, <sub>, <sup>) kept, because some Micro mineral names use it.
	 * Never for data that is stored or sent to an app.
	 */
	function strabo_h_deep($v) {
		if (is_string($v)) return preg_replace('#&lt;(/?(?:i|b|sub|sup))&gt;#i', '<$1>', strabo_h($v));
		if (is_array($v)) { $o = array(); foreach ($v as $k => $x) $o[is_string($k) ? strabo_h($k) : $k] = strabo_h_deep($x); return $o; }
		if (is_object($v)) { $o = new stdClass(); foreach (get_object_vars($v) as $k => $x) $o->{strabo_h($k)} = strabo_h_deep($x); return $o; }
		return $v;
	}

	/** An address a person typed, for href: web and mail addresses only, else '#'. */
	function strabo_href($v) {
		$v = trim((string)$v);
		if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $v) && !preg_match('#^(https?|mailto):#i', $v)) return '#';
		return strabo_h($v);
	}
}
