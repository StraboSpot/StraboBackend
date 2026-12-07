<?php
/**
 * File: samplesdb/lib/external_links.php
 * Description: A sample's links to records in outside databases (MagIC,
 *              EarthChem and the like), asked for by Ellen Nelson
 *              2026-12-07. Kept on the sample as a list of {name, url} in
 *              strabosamples.samples.external_links (JSONB).
 *
 *              One place decides what a valid list is, and how a list
 *              reads as one spreadsheet cell and back:
 *
 *                MagIC: https://earthref.org/MagIC/12345; EarthChem: https://...
 *
 *              Only http and https addresses are taken: the links are
 *              printed on sample pages that anyone may open.
 *
 * @package    StraboSpot Web Site / StraboSamples
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

if (!function_exists('samples_external_links_normalize')) {

    define('SAMPLES_EXTERNAL_LINKS_MAX', 20);
    define('SAMPLES_EXTERNAL_LINK_NAME_MAX', 100);
    define('SAMPLES_EXTERNAL_LINK_URL_MAX', 2000);

    /**
     * Checks and tidies a list of links as a client sent it.
     *
     * @param mixed $input null, a list of {name, url} (arrays or objects),
     *                     or that list as a JSON string
     * @return array {ok: true, links: [{name, url}, ...]} (an empty list
     *               means "no links"), or {ok: false, index, reason} where
     *               reason is one of not_a_list, too_many, not_an_entry,
     *               url_missing, url_invalid, url_too_long, name_too_long
     */
    function samples_external_links_normalize($input)
    {
        if ($input === null || $input === '') return array('ok' => true, 'links' => array());
        if (is_string($input)) {
            $input = json_decode($input, true);
            if (json_last_error() !== JSON_ERROR_NONE) return array('ok' => false, 'index' => null, 'reason' => 'not_a_list');
            if ($input === null) return array('ok' => true, 'links' => array());
        }
        if (is_object($input)) $input = (array)$input;
        if (!is_array($input) || ($input && array_keys($input) !== range(0, count($input) - 1))) {
            return array('ok' => false, 'index' => null, 'reason' => 'not_a_list');
        }

        $links = array();
        $seen = array();
        foreach ($input as $i => $entry) {
            if (is_object($entry)) $entry = (array)$entry;
            if (!is_array($entry)) return array('ok' => false, 'index' => $i, 'reason' => 'not_an_entry');
            $url  = isset($entry['url'])  && is_scalar($entry['url'])  ? trim((string)$entry['url'])  : '';
            $name = isset($entry['name']) && is_scalar($entry['name']) ? trim(preg_replace('/\s+/u', ' ', (string)$entry['name'])) : '';
            if ($url === '' && $name === '') continue;   // an empty row of the form
            if ($url === '') return array('ok' => false, 'index' => $i, 'reason' => 'url_missing');
            if (strlen($url) > SAMPLES_EXTERNAL_LINK_URL_MAX) return array('ok' => false, 'index' => $i, 'reason' => 'url_too_long');
            if (!samples_external_link_url_ok($url)) return array('ok' => false, 'index' => $i, 'reason' => 'url_invalid');
            if ($name === '') $name = samples_external_link_default_name($url);
            if (mb_strlen($name) > SAMPLES_EXTERNAL_LINK_NAME_MAX) return array('ok' => false, 'index' => $i, 'reason' => 'name_too_long');
            if (isset($seen[$url])) continue;            // the same address twice
            $seen[$url] = true;
            $links[] = array('name' => $name, 'url' => $url);
        }
        if (count($links) > SAMPLES_EXTERNAL_LINKS_MAX) return array('ok' => false, 'index' => null, 'reason' => 'too_many');
        return array('ok' => true, 'links' => $links);
    }

    /**
     * A stored list as it is handed out: every row that is a valid link,
     * as {name, url} in that order (JSONB does not keep key order). A row
     * that is not a web address is left out, whatever put it there.
     *
     * @param mixed $stored the column's value: JSON text, a decoded list, or null
     * @return array list of {name, url}
     */
    function samples_external_links_stored($stored)
    {
        if (is_string($stored)) $stored = json_decode($stored, true);
        if (!is_array($stored)) return array();
        $out = array();
        foreach ($stored as $entry) {
            $one = samples_external_links_normalize(array($entry));
            if (!empty($one['ok']) && $one['links']) $out[] = $one['links'][0];
        }
        return $out;
    }

    /** An absolute http or https address with a host, and nothing a browser would not take. */
    function samples_external_link_url_ok($url)
    {
        if (!is_string($url) || preg_match('/[\s<>"\'`\\\\\x00-\x1F\x7F]/', $url)) return false;
        if (!preg_match('#^https?://#i', $url)) return false;
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) return false;
        if (isset($parts['user']) || isset($parts['pass'])) return false;   // no name:password@ in a printed link
        return (bool)preg_match('/^[A-Za-z0-9.\-]+$|^\[[0-9A-Fa-f:.]+\]$/', $parts['host']);
    }

    /** The site's name stands in when a link has no name: its host without "www." */
    function samples_external_link_default_name($url)
    {
        $host = (string)parse_url($url, PHP_URL_HOST);
        return preg_replace('/^www\./i', '', $host);
    }

    /** A stored list as one spreadsheet cell: "Name: address; Name: address". */
    function samples_external_links_to_text($links)
    {
        $links = samples_external_links_stored($links);
        $parts = array();
        foreach ($links as $l) {
            if (!is_array($l) || empty($l['url'])) continue;
            $name = isset($l['name']) ? trim((string)$l['name']) : '';
            $parts[] = ($name !== '' ? $name . ': ' : '') . $l['url'];
        }
        return implode('; ', $parts);
    }

    /**
     * One spreadsheet cell back to a list. Every web address in the cell
     * is one link; the words in front of it (up to the address before) are
     * its name. So "MagIC: https://a; EarthChem https://b", one link per
     * line, or bare addresses all read the same way.
     *
     * @return array as samples_external_links_normalize(); reason
     *               no_address when the cell holds words but no address
     */
    function samples_external_links_from_text($cell)
    {
        $cell = trim((string)$cell);
        if ($cell === '') return array('ok' => true, 'links' => array());
        if (!preg_match_all('#https?://\S+#i', $cell, $m, PREG_OFFSET_CAPTURE)) {
            return array('ok' => false, 'index' => null, 'reason' => 'no_address');
        }
        $entries = array();
        $at = 0;
        foreach ($m[0] as $hit) {
            list($url, $pos) = $hit;
            $name = trim(substr($cell, $at, $pos - $at), " \t\r\n;,|");
            $name = trim(preg_replace('/\s*[:=\-]$/', '', $name));
            $at = $pos + strlen($url);
            $entries[] = array('name' => $name, 'url' => rtrim($url, ';,|'));
        }
        if (trim(substr($cell, $at), " \t\r\n;,|") !== '') {
            return array('ok' => false, 'index' => count($entries), 'reason' => 'no_address');
        }
        return samples_external_links_normalize($entries);
    }

    /** A sentence for a person, for the reasons above. */
    function samples_external_links_reason_text($reason)
    {
        switch ($reason) {
            case 'too_many':      return 'A sample can hold up to ' . SAMPLES_EXTERNAL_LINKS_MAX . ' external links.';
            case 'url_missing':   return 'A link has a name but no web address.';
            case 'url_invalid':   return 'A link is not a web address. It must start with http:// or https://.';
            case 'url_too_long':  return 'A web address is longer than ' . SAMPLES_EXTERNAL_LINK_URL_MAX . ' characters.';
            case 'name_too_long': return 'A link name is longer than ' . SAMPLES_EXTERNAL_LINK_NAME_MAX . ' characters.';
            case 'no_address':    return 'No web address found. Write each link as "Name: https://...".';
            default:              return 'The external links could not be read.';
        }
    }
}
